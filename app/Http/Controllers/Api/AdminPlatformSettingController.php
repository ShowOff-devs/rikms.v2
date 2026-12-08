<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PlatformSettingResource;
use App\Models\PlatformSetting;
use App\Services\BackupReadinessService;
use App\Services\PdfWatermarkService;
use App\Services\PlatformSettingsService;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AdminPlatformSettingController extends Controller
{
    private const LOGO_RULES = ['file', 'image', 'mimetypes:image/png,image/jpeg,image/webp', 'mimes:png,jpg,jpeg,webp', 'max:2048', 'dimensions:min_width=16,min_height=16,max_width=4096,max_height=4096'];

    public function pdfWatermarkReadiness(PdfWatermarkService $watermarks): JsonResponse
    {
        $ready = $watermarks->ready(roundTrip: true);

        return response()->json(['status' => $ready ? 'ready' : 'failed'], $ready ? 200 : 503)
            ->header('Cache-Control', 'private, no-store');
    }

    public function backupReadiness(BackupReadinessService $readiness): JsonResponse
    {
        return ApiResponse::success(
            'Backup destination readiness checked.',
            $readiness->inspect(),
        );
    }

    public function update(Request $request, PlatformSetting $setting, PlatformSettingsService $settings): JsonResponse
    {
        $validated = $request->validate([
            'value' => ['nullable'],
            'confirm_maintenance_mode' => ['sometimes', 'boolean'],
            'expected_version' => ['sometimes', 'nullable', 'string', 'size:64'],
        ]);

        if (! $settings->has($setting->key)) {
            throw ValidationException::withMessages([
                'setting' => 'Unknown platform setting.',
            ]);
        }

        $updated = $this->saveSettings($request, $settings, [
            'settings' => [$setting->key => $validated['value'] ?? null],
            'expected_versions' => array_key_exists('expected_version', $validated)
                ? [$setting->key => $validated['expected_version']]
                : [],
            'confirm_maintenance_mode' => $validated['confirm_maintenance_mode'] ?? false,
        ]);

        return ApiResponse::success(
            'Platform setting updated.',
            (new PlatformSettingResource($updated->first()))->resolve($request),
        );
    }

    public function bulkUpdate(Request $request, PlatformSettingsService $settings): JsonResponse
    {
        if ($request->hasFile('logo') || $request->has('payload')) {
            $multipart = $request->validate([
                'payload' => ['required', 'string', 'json'],
                'logo' => ['required', ...self::LOGO_RULES],
            ]);
            $payload = json_decode($multipart['payload'], true);
            $request->replace(is_array($payload) ? $payload : []);
        }

        $validated = $request->validate([
            'settings' => ['required', 'array', 'max:100'],
            'settings.*' => ['nullable'],
            'confirm_maintenance_mode' => ['sometimes', 'boolean'],
            'expected_versions' => ['sometimes', 'array'],
            'expected_versions.*' => ['nullable', 'string', 'size:64'],
        ]);

        $unknownKeys = array_values(array_diff(array_keys($validated['settings']), $settings->keys()));

        if ($unknownKeys !== []) {
            throw ValidationException::withMessages([
                'settings' => 'Unsupported platform setting keys: '.implode(', ', $unknownKeys),
            ]);
        }

        $unknownVersionKeys = array_values(array_diff(
            array_keys($validated['expected_versions'] ?? []),
            array_keys($validated['settings']),
        ));

        if ($unknownVersionKeys !== []) {
            throw ValidationException::withMessages([
                'expected_versions' => 'Version checks were supplied for settings that are not being updated.',
            ]);
        }

        $logo = $multipart['logo'] ?? null;
        if ($logo && ! array_key_exists('site.logo_url', $validated['settings'])) {
            throw ValidationException::withMessages(['logo' => 'Include the logo setting in the update.']);
        }

        $updated = $this->saveSettings($request, $settings, $validated, $logo);

        AuditLogger::record(
            $request,
            'platform_settings.bulk_updated',
            null,
            null,
            ['keys' => $updated->pluck('key')->values()->all()],
        );

        return ApiResponse::success(
            'Platform settings updated.',
            PlatformSettingResource::collection($updated)->resolve($request),
            ['updated_count' => $updated->count()],
        );
    }

    private function saveSettings(Request $request, PlatformSettingsService $settings, array $validated, ?UploadedFile $logo = null): Collection
    {
        $values = collect($validated['settings'])->map(
            fn (mixed $value, string $key): mixed => $settings->normalize($key, $value),
        )->all();
        $enabledKey = PlatformSettingsService::MAINTENANCE_ENABLED;
        $noticeKey = PlatformSettingsService::MAINTENANCE_NOTICE_TEXT;
        $keys = array_keys($values);
        $changesMaintenance = array_intersect($keys, [$enabledKey, $noticeKey]) !== [];
        if ($changesMaintenance) {
            $keys = array_unique([...$keys, $enabledKey, $noticeKey]);
        }
        $path = null;

        try {
            $updated = DB::transaction(function () use ($request, $validated, $settings, $logo, $values, $keys, $changesMaintenance, &$path) {
                $existingSettings = PlatformSetting::query()
                    ->whereIn('key', $keys)
                    ->orderBy('key')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('key');

                foreach ($validated['expected_versions'] ?? [] as $key => $expectedVersion) {
                    $existingSetting = $existingSettings->get($key);
                    $actualVersion = $existingSetting ? $this->settingVersion($existingSetting) : null;

                    if ($actualVersion !== $expectedVersion) {
                        throw new HttpResponseException(ApiResponse::error(
                            'Platform settings changed while you were editing. Refresh before saving again.',
                            ['settings.'.$key => ['This setting has changed since it was loaded.']],
                            409,
                        ));
                    }
                }

                if ($changesMaintenance) {
                    $this->validateMaintenance($values, $existingSettings, $settings, (bool) ($validated['confirm_maintenance_mode'] ?? false));
                }

                if ($logo) {
                    $storedPath = $logo->store('platform/logos', 'public');
                    if ($storedPath === false) {
                        throw new \RuntimeException('Unable to store the platform logo.');
                    }
                    $path = $storedPath;
                    $values['site.logo_url'] = Storage::disk('public')->url($path);
                    AuditLogger::record($request, 'platform_setting.logo_uploaded', null, null, [
                        'logo_url' => $values['site.logo_url'],
                        'file_name' => $logo->getClientOriginalName(),
                    ]);
                }

                return collect($values)
                    ->map(function ($value, string $key) use ($request, $settings, $existingSettings): PlatformSetting {
                        $definition = $settings->definition($key);
                        $setting = $existingSettings->get($key) ?? new PlatformSetting(['key' => $key]);
                        $oldValues = $setting->exists ? $this->auditValues($setting) : null;
                        $setting->forceFill([
                            'value' => $settings->serialize($key, $value),
                            'type' => $definition['type'],
                            'group' => $definition['group'],
                            'label' => $definition['label'],
                            'description' => $definition['description'] ?? $setting->description,
                            'is_public' => (bool) ($definition['is_public'] ?? false),
                            'is_encrypted' => false,
                            'updated_by' => $request->user()->id,
                            'notification_policy_confirmed' => str_starts_with($key, 'notifications.'),
                        ])->save();

                        AuditLogger::record(
                            $request,
                            'platform_setting.updated',
                            $setting,
                            $oldValues,
                            $this->auditValues($setting),
                        );

                        return $setting;
                    })
                    ->values();
            });
        } catch (\Throwable $exception) {
            if ($path !== null) {
                Storage::disk('public')->delete($path);
            }

            throw $exception;
        }
        $settings->forgetCache();

        return $updated;
    }

    public function uploadLogo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'logo' => ['required', ...self::LOGO_RULES],
        ]);

        $path = $validated['logo']->store('platform/logos', 'public');
        $url = Storage::disk('public')->url($path);

        AuditLogger::record(
            $request,
            'platform_setting.logo_uploaded',
            null,
            null,
            [
                'logo_url' => $url,
                'file_name' => $validated['logo']->getClientOriginalName(),
            ],
        );

        return ApiResponse::success('Platform logo uploaded.', [
            'logo_url' => $url,
            'file_name' => $validated['logo']->getClientOriginalName(),
            'uploaded_at' => now()->toISOString(),
        ], [], 201);
    }

    private function auditValues(PlatformSetting $setting): array
    {
        return [
            'key' => $setting->key,
            'value' => $setting->is_encrypted ? '[encrypted]' : $setting->value,
            'type' => $setting->type,
            'group' => $setting->group,
        ];
    }

    private function settingVersion(PlatformSetting $setting): string
    {
        return hash('sha256', implode("\0", [
            (string) $setting->key,
            (string) $setting->value,
            (string) $setting->type,
            $setting->updated_at?->toISOString() ?? '',
            ...($setting->notification_policy_confirmed ? ['confirmed'] : []),
        ]));
    }

    private function validateMaintenance(
        array $values,
        Collection $existing,
        PlatformSettingsService $settings,
        bool $confirmed,
    ): void {
        $enabledKey = PlatformSettingsService::MAINTENANCE_ENABLED;
        $noticeKey = PlatformSettingsService::MAINTENANCE_NOTICE_TEXT;
        $wasEnabled = filter_var($existing->get($enabledKey)?->value, FILTER_VALIDATE_BOOLEAN);
        if (! ($values[$enabledKey] ?? $wasEnabled)) {
            return;
        }

        if (! $wasEnabled && ! $confirmed) {
            throw ValidationException::withMessages([
                'confirm_maintenance_mode' => 'Confirm maintenance mode before enabling it.',
            ]);
        }

        $notice = array_key_exists($noticeKey, $values)
            ? $values[$noticeKey]
            : ($existing->get($noticeKey)?->value ?? $settings->definition($noticeKey)['default']);
        if (trim((string) $notice) === '') {
            throw ValidationException::withMessages([
                'settings.'.$noticeKey => 'Maintenance message is required when maintenance mode is enabled.',
            ]);
        }
    }
}
