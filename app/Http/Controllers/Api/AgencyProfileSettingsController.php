<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\UploadConstraintException;
use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\Notification;
use App\Models\Research;
use App\Models\User;
use App\Services\AgencyUploadPermit;
use App\Services\PlatformSettingsService;
use App\Services\PrivilegedCredentialSessions;
use App\Services\RequiredAuditWriter;
use App\Services\SafeAgencyImageUpload;
use App\Services\SessionTimeoutResolver;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\SecurityEventLogger;
use App\Support\Statuses;
use App\Support\UserName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

class AgencyProfileSettingsController extends Controller
{
    public function __construct(
        private readonly SessionTimeoutResolver $timeoutResolver,
        private readonly SafeAgencyImageUpload $images,
        private readonly RequiredAuditWriter $audit,
    ) {}

    public function profile(Request $request): JsonResponse
    {
        return ApiResponse::success('Agency profile retrieved.', $this->profilePayload($request));
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $agency = $request->user()->agency;

        $rules = [
            'agencyName' => ['required', 'string', 'max:255', Rule::unique('agencies', 'current_name')->ignore($agency->id)],
            'agencyShortName' => ['required', 'string', 'max:255', Rule::unique('agencies', 'current_short_name')->ignore($agency->id)],
            'agencyDescription' => ['required', 'string', 'max:1000'],
            'agencyWebsite' => ['required', 'url', 'max:255'],
            'agencyContactEmail' => ['required', 'email', 'max:255'],
            'agencyOfficeAddress' => ['required', 'string', 'max:1000'],
        ];
        $validated = $request->validate($rules);

        $oldValues = $agency->only(['name', 'short_name', 'description', 'website', 'email', 'address', 'logo_path']);

        try {
            $agency->update([
                'name' => $validated['agencyName'],
                'short_name' => $validated['agencyShortName'],
                'description' => $validated['agencyDescription'],
                'website' => $validated['agencyWebsite'],
                'email' => $validated['agencyContactEmail'],
                'address' => $validated['agencyOfficeAddress'],
            ]);
        } catch (UniqueConstraintViolationException) {
            $request->validate($rules);
            abort(409, 'An agency with this name or short name was just saved. Review the names and try again.');
        }

        AuditLogger::record(
            $request,
            'agency.profile.updated',
            $agency,
            $oldValues,
            $agency->fresh()->only(array_keys($oldValues)),
        );

        return ApiResponse::success('Agency profile updated.', $this->profilePayload($request));
    }

    public function uploadLogo(Request $request): JsonResponse
    {
        $agency = $request->user()->agency;

        try {
            $upload = $this->replaceImage($request, 'logo', $agency, 'agency-logos', 'logo_path', 'agency.logo_uploaded');
        } catch (UploadConstraintException $exception) {
            return $this->imageError($exception, 'logo');
        }

        return ApiResponse::success('Agency logo uploaded.', [
            ...$this->profilePayloadForAgency($agency->refresh(), $request),
            ...$upload,
        ], [], 201);
    }

    public function removeLogo(Request $request): JsonResponse
    {
        $agency = $request->user()->agency;
        $oldLogoPath = DB::transaction(function () use ($agency, $request): ?string {
            $locked = $agency->newQuery()->lockForUpdate()->findOrFail($agency->id);
            $old = $locked->logo_path;
            $locked->update(['logo_path' => null]);

            AuditLogger::record(
                $request,
                'agency.logo_removed',
                $locked,
                ['logo_path' => $old],
                ['logo_path' => null],
            );

            return $old;
        });

        $agency->refresh();
        $this->deletePublicDiskFile($oldLogoPath, ['agency-logos/']);

        return ApiResponse::success('Agency logo removed.', [
            ...$this->profilePayloadForAgency($agency, $request),
            'success' => true,
        ]);
    }

    public function settings(Request $request): JsonResponse
    {
        return ApiResponse::success('Agency settings retrieved.', $this->settingsPayload($request));
    }

    public function updateAccount(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fullName' => ['required', 'string', 'max:255'],
            'emailAddress' => ['required', 'email', 'max:255', 'unique:users,email,'.$request->user()->id],
            'currentPassword' => ['nullable', 'string'],
        ]);

        $user = $request->user();
        $emailChanged = strcasecmp($user->email, $validated['emailAddress']) !== 0;

        if ($emailChanged) {
            $request->validate([
                'currentPassword' => ['required', 'current_password:web'],
            ]);
        }

        $oldValues = $user->only(['name', 'first_name', 'last_name', 'email', 'email_verified_at']);

        $user->forceFill([
            ...UserName::attributes($validated['fullName']),
            'email' => $validated['emailAddress'],
            'email_verified_at' => $emailChanged ? null : $user->email_verified_at,
        ])->save();

        AuditLogger::record($request, 'agency.account.updated', $user, $oldValues, $user->fresh()->only(array_keys($oldValues)));

        if ($emailChanged) {
            $user->sendEmailVerificationNotification();
            AuditLogger::record($request, 'agency.account.email_changed', $user, null, null, [
                'verification_required' => true,
                'email_domain' => str($user->email)->after('@')->toString(),
            ]);
        }

        return ApiResponse::success(
            $emailChanged ? 'Profile updated successfully. Please verify your new email address before continuing.' : 'Profile updated successfully.',
            [
                ...$this->settingsPayload($request)['account'],
                'email_verification_required' => $emailChanged,
            ],
        );
    }

    public function updateNotifications(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'notifyNewAccessRequests' => ['required', 'boolean'],
            'notifyRequestApprovalsDenials' => ['required', 'boolean'],
            'notifyNewResearchUploads' => ['required', 'boolean'],
            'browserNotifications' => ['sometimes', 'boolean', 'declined'],
            'weeklyDigest' => ['required', 'boolean'],
            'monthlyAnalyticsReport' => ['required', 'boolean'],
        ]);
        unset($validated['browserNotifications']);

        $user = $request->user();
        $oldValues = $this->notificationPreferences($user->notification_preferences ?? []);
        $changedKeys = collect($validated)->filter(fn ($value, $key) => ($oldValues[$key] ?? null) !== $value)->keys()->values()->all();

        $user->update(['notification_preferences' => $validated]);

        if ($changedKeys !== []) {
            AuditLogger::record($request, 'agency.notification_settings.updated', $user, $oldValues, $validated, [
                'changed_keys' => $changedKeys,
            ]);
        }

        return ApiResponse::success('Agency notification settings updated.', $validated);
    }

    public function updateSecurity(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sessionTimeout' => ['nullable', 'integer', 'min:5', 'max:240'],
        ]);

        $oldValues = $request->user()->only(['security_preferences']);

        $request->user()->update([
            'security_preferences' => [
                'sessionTimeout' => $validated['sessionTimeout'] ?? 30,
            ],
        ]);

        AuditLogger::record(
            $request,
            'agency.security_settings.updated',
            $request->user(),
            $oldValues,
            $request->user()->fresh()->only(['security_preferences']),
        );

        return ApiResponse::success('Agency security settings updated.', $this->settingsPayload($request)['security']);
    }

    public function revokeSession(Request $request, string $sessionId): JsonResponse
    {
        if (config('session.driver') !== 'database') {
            return ApiResponse::error('Session revocation requires the database session driver.', [], 409);
        }

        if ($request->hasSession() && $sessionId === $request->session()->getId()) {
            return ApiResponse::error('The current session cannot be revoked from this panel.', [
                'session' => ['Sign out to end your current session.'],
            ], 422);
        }

        $deleted = DB::table(config('session.table', 'sessions'))
            ->where('id', $sessionId)
            ->where('user_id', $request->user()->id)
            ->delete();

        if (! $deleted) {
            return ApiResponse::error('Session was not found.', [], 404);
        }

        AuditLogger::record($request, 'agency_session.revoked', null, null, [
            'session_id' => $sessionId,
        ]);

        SecurityEventLogger::record($request, 'session.revoked', $request->user(), 'medium', [
            'session_id' => $sessionId,
            'revocation_scope' => 'agency_settings',
        ]);

        return ApiResponse::success('Agency session revoked.', [
            'id' => $sessionId,
            'revokedAt' => now()->toISOString(),
        ]);
    }

    public function uploadProfilePhoto(Request $request): JsonResponse
    {
        $user = $request->user();

        try {
            $upload = $this->replaceImage($request, 'photo', $user, 'profile-photos', 'profile_photo_path', 'agency.profile_photo_uploaded');
        } catch (UploadConstraintException $exception) {
            return $this->imageError($exception, 'photo');
        }

        $photo = $user->refresh()->profile_photo_path;

        return ApiResponse::success('Profile photo updated successfully.', [
            'profilePhotoUrl' => $photo ? Storage::disk('public')->url($photo) : null,
            ...$upload,
        ], [], 201);
    }

    public function removeProfilePhoto(Request $request): JsonResponse
    {
        $user = $request->user();
        $oldPhotoPath = DB::transaction(function () use ($user, $request): ?string {
            $locked = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
            $old = $locked->profile_photo_path;
            $locked->update(['profile_photo_path' => null]);
            AuditLogger::record($request, 'agency.profile_photo_removed', $locked, ['profile_photo_path' => $old], ['profile_photo_path' => null]);

            return $old;
        });

        $this->deletePublicDiskFile($oldPhotoPath, ['profile-photos/']);

        return ApiResponse::success('Profile photo removed successfully.', ['profilePhotoUrl' => null]);
    }

    /** @return array{fileName: string, uploadedAt: string} */
    private function replaceImage(Request $request, string $field, Model $owner, string $directory, string $attribute, string $event): array
    {
        $request->validate([$field => ['required', 'file']]);
        $file = $request->file($field);
        if ($file->getSize() > $this->images->limits()['maxKiB'] * 1024) {
            throw new UploadConstraintException('The image exceeds the upload size limit.', statusCode: 413);
        }

        $path = $this->images->store($request, $file, $directory.'/'.$owner->getKey());

        try {
            $oldPath = DB::transaction(function () use ($request, $owner, $attribute, $path, $event, $file): ?string {
                $locked = $owner->newQuery()->lockForUpdate()->findOrFail($owner->getKey());
                AgencyUploadPermit::assertCurrent($request);
                $old = $locked->getAttribute($attribute);
                $locked->update([$attribute => $path]);
                $this->audit->record($request, $event, $locked, [$attribute => $old], [$attribute => $path], [
                    'size_bytes' => $file->getSize(),
                ]);

                return $old;
            });
        } catch (Throwable $exception) {
            $this->images->removeNewImage($path);

            throw $exception;
        }

        $this->deletePublicDiskFile($oldPath, [$directory.'/']);

        return ['fileName' => $file->getClientOriginalName(), 'uploadedAt' => now()->toISOString()];
    }

    private function imageError(UploadConstraintException $exception, string $field): JsonResponse
    {
        return ApiResponse::error($exception->getMessage(), [$field => [$exception->getMessage()]], $exception->statusCode);
    }

    public function changePassword(Request $request, PrivilegedCredentialSessions $sessions): JsonResponse
    {
        $validated = $request->validate([
            'currentPassword' => ['required', 'string'],
            'newPassword' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;
        $user = DB::transaction(function () use ($request, $sessions, $currentSessionId, $validated): User {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);

            if (! Hash::check($validated['currentPassword'], $user->password)) {
                throw ValidationException::withMessages(['currentPassword' => [__('validation.current_password')]]);
            }

            $user->password = Hash::make($validated['newPassword']);
            $sessions->revoke($user, $currentSessionId);
            $this->audit->record($request, 'agency.account.password_changed', $user);
            if (app(PlatformSettingsService::class)->systemNotificationsEnabled(PlatformSettingsService::SECURITY_ALERTS)) {
                Notification::create([
                    'user_id' => $user->id,
                    'agency_id' => $user->agency_id,
                    'type' => 'security.password_changed',
                    'title' => 'Password updated',
                    'message' => 'Your password was updated. Other active sessions have been signed out.',
                    'data' => ['changed_at' => now()->toISOString()],
                    'priority' => 'high',
                    'status' => 'unread',
                    'action_url' => '/agency/settings',
                ]);
            }

            return $user;
        });

        if ($request->hasSession()) {
            $sessions->keepCurrent($request, $user, regenerateCsrfToken: false);
        }

        SecurityEventLogger::record($request, 'password.changed', $user, 'medium', ['other_sessions_revoked' => true]);

        return ApiResponse::success('Password updated successfully. Other active sessions have been signed out.', [
            'success' => true,
            'changedAt' => now()->toISOString(),
        ]);
    }

    public function requestDeactivation(Request $request): JsonResponse
    {
        if ($request->user()->deactivation_requested_at !== null) {
            return ApiResponse::success('Agency account deactivation request is already pending.', [
                'status' => 'submitted',
                'requestedAt' => $request->user()->deactivation_requested_at?->toISOString(),
            ]);
        }

        $oldValues = $request->user()->only(['deactivation_requested_at']);

        $request->user()->update(['deactivation_requested_at' => now()]);

        AuditLogger::record(
            $request,
            'agency.deactivation_requested',
            $request->user(),
            $oldValues,
            $request->user()->fresh()->only(['deactivation_requested_at']),
        );

        return ApiResponse::success('Agency account deactivation requested.', [
            'status' => 'submitted',
            'requestedAt' => $request->user()->fresh()->deactivation_requested_at?->toISOString(),
        ]);
    }

    private function profilePayload(Request $request): array
    {
        return $this->profilePayloadForAgency($request->user()->agency, $request);
    }

    private function profilePayloadForAgency(Agency $agency, Request $request): array
    {
        return [
            'id' => (string) $agency->id,
            'name' => $agency->name,
            'shortName' => $agency->short_name ?: $agency->name,
            'description' => $agency->description ?: '',
            'website' => $agency->website ?: '',
            'contactEmail' => $agency->email ?: '',
            'officeAddress' => $agency->address ?: '',
            'logoPath' => $agency->logo_path,
            'logoUrl' => $agency->logo_url,
            'logo_path' => $agency->logo_path,
            'logo_url' => $agency->logo_url,
            'slug' => $agency->slug,
            'researchSummary' => $this->researchSummary($request),
            'updatedAt' => $agency->updated_at?->toISOString(),
        ];
    }

    private function settingsPayload(Request $request): array
    {
        $user = $request->user()->loadMissing('agency');
        $notifications = $this->notificationPreferences($user->notification_preferences ?? []);
        $security = array_merge($this->defaultSecurityPreferences($user), $user->security_preferences ?? []);

        return [
            'account' => [
                'fullName' => $user->name,
                'emailAddress' => $user->email,
                'role' => $user->role,
                'agency' => $user->agency?->short_name ?? $user->agency?->name ?? '',
                'profilePhotoUrl' => $user->profile_photo_path ? Storage::disk('public')->url($this->publicDiskPath($user->profile_photo_path)) : null,
            ],
            'notifications' => $notifications,
            'security' => [
                'twoFactorEnabled' => $user->hasEnabledTwoFactorAuthentication(),
                'sessionTimeout' => $this->timeoutResolver->resolve($user->security_preferences ?? []),
                'sessionManagementAvailable' => config('session.driver') === 'database',
                'activeSessions' => $this->activeSessions($request),
                'deactivationRequested' => $user->deactivation_requested_at !== null,
                'deactivationRequestedAt' => $user->deactivation_requested_at?->toISOString(),
            ],
        ];
    }

    private function researchSummary(Request $request): array
    {
        $query = Research::query()
            ->where('agency_id', $request->user()->agency_id)
            ->whereNull('archived_at');

        return [
            'totalResearchPublications' => (clone $query)->count(),
            'publishedResearch' => (clone $query)->where('status', Statuses::RESEARCH_PUBLISHED)->count(),
            'draftResearch' => (clone $query)->where('status', Statuses::RESEARCH_DRAFT)->count(),
        ];
    }

    private function activeSessions(Request $request): array
    {
        $sessions = config('session.driver') === 'database'
            ? \DB::table(config('session.table', 'sessions'))
                ->where('user_id', $request->user()->id)
                ->orderByDesc('last_activity')
                ->get()
            : collect();

        $timeout = $this->timeoutResolver->resolve($request->user()->security_preferences ?? []);

        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;

        return $sessions->map(function ($session) use ($currentSessionId, $timeout): array {
            $lastActivity = now()->setTimestamp((int) $session->last_activity);

            return [
                'id' => (string) $session->id,
                'device' => 'Browser session',
                'browser' => $this->browserFromUserAgent((string) $session->user_agent),
                'operatingSystem' => $this->operatingSystemFromUserAgent((string) $session->user_agent),
                'location' => $session->ip_address ?: 'Unknown location',
                'isCurrent' => $currentSessionId !== null && (string) $session->id === $currentSessionId,
                'status' => $lastActivity->diffInMinutes(now()) > $timeout ? 'expired' : 'active',
            ];
        })->values()->all();
    }

    private function notificationPreferences(array $stored): array
    {
        $defaults = [
            'notifyNewAccessRequests' => true,
            'notifyRequestApprovalsDenials' => true,
            'notifyNewResearchUploads' => true,
            'weeklyDigest' => false,
            'monthlyAnalyticsReport' => false,
        ];

        return array_replace($defaults, array_intersect_key($stored, $defaults));
    }

    private function defaultSecurityPreferences($user): array
    {
        return [
            'sessionTimeout' => $this->timeoutResolver->resolve($user->security_preferences ?? []),
        ];
    }

    private function publicDiskPath(string $storedValue): string
    {
        if (Str::startsWith($storedValue, ['http://', 'https://', '/storage/'])) {
            $path = parse_url($storedValue, PHP_URL_PATH);

            return ltrim(Str::after((string) $path, '/storage/'), '/');
        }

        return ltrim($storedValue, '/');
    }

    private function browserFromUserAgent(string $userAgent): string
    {
        return str($userAgent)->contains('Firefox') ? 'Firefox'
            : (str($userAgent)->contains('Edg') ? 'Microsoft Edge'
            : (str($userAgent)->contains('Chrome') ? 'Chrome'
            : (str($userAgent)->contains('Safari') ? 'Safari' : 'Unknown browser')));
    }

    private function operatingSystemFromUserAgent(string $userAgent): string
    {
        $agent = str($userAgent);

        return match (true) {
            $agent->contains(['iPhone', 'iPad', 'iPod']) => 'iOS',
            $agent->contains('Android') => 'Android',
            $agent->contains('Windows') => 'Windows',
            $agent->contains('Mac OS') => 'macOS',
            $agent->contains('Linux') => 'Linux',
            default => 'Unknown OS',
        };
    }

    /**
     * @param  list<string>  $allowedDirectories
     */
    private function deletePublicDiskFile(?string $storedValue, array $allowedDirectories): void
    {
        if (! $storedValue) {
            return;
        }

        $path = $storedValue;

        if (Str::startsWith($storedValue, ['http://', 'https://', '/storage/'])) {
            $path = parse_url($storedValue, PHP_URL_PATH);

            if (! is_string($path) || ! Str::contains($path, '/storage/')) {
                return;
            }

            $path = ltrim(Str::after($path, '/storage/'), '/');
        }

        $relativePath = ltrim((string) $path, '/');

        if ($relativePath !== '' && Str::startsWith($relativePath, $allowedDirectories)
            && ! str_contains($relativePath, '\\') && ! preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $relativePath)) {
            $this->images->removeNewImage($relativePath);
        }
    }
}
