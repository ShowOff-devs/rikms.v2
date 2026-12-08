<?php

use App\Jobs\ClassifyResearchSdgJob;
use App\Jobs\ExtractResearchMetadataJob;
use App\Jobs\ParsePdfDocumentJob;
use App\Models\AccessRequest;
use App\Models\Agency;
use App\Models\Notification;
use App\Models\PlatformSetting;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\Role;
use App\Models\User;
use App\Notifications\ResearchOwnerAccessRequestNotification;
use App\Notifications\WeeklyAgencyDigestNotification;
use App\Services\PlatformSettingsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

function platformSettingsSet(string $key, mixed $value, string $type = 'boolean'): void
{
    $service = app(PlatformSettingsService::class);
    $definition = $service->definition($key);

    PlatformSetting::updateOrCreate(
        ['key' => $key],
        [
            'value' => $service->serialize($key, $value),
            'type' => $definition['type'] ?? $type,
            'group' => $definition['group'] ?? 'tests',
            'label' => $definition['label'] ?? $key,
            'description' => $definition['description'] ?? null,
            'is_public' => (bool) ($definition['is_public'] ?? false),
            'is_encrypted' => false,
        ],
    );

    $service->forgetCache();
}

function platformSettingsRole(string $slug): Role
{
    return Role::updateOrCreate(
        ['slug' => $slug],
        [
            'name' => str($slug)->replace('_', ' ')->title()->toString(),
            'display_name' => str($slug)->replace('_', ' ')->title()->toString(),
            'is_system' => true,
            'is_active' => true,
        ],
    );
}

function platformSettingsAgency(string $slug = 'settings-enforcement-agency'): Agency
{
    return Agency::create([
        'slug' => $slug,
        'name' => str($slug)->replace('-', ' ')->title()->toString(),
        'short_name' => str($slug)->upper()->limit(12, '')->toString(),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

function platformSettingsUser(string $role, ?Agency $agency = null, bool $withTwoFactor = false): User
{
    $factory = $withTwoFactor ? User::factory()->withTwoFactor() : User::factory();
    $user = $factory->create([
        'agency_id' => $agency?->id,
        'role' => $role,
        'status' => 'active',
    ]);

    $user->roles()->syncWithoutDetaching([
        platformSettingsRole($role)->id => ['assigned_at' => now()],
    ]);

    return $user;
}

function platformSettingsResearch(Agency $agency, User $uploader, string $status = 'draft'): Research
{
    return Research::create([
        'slug' => 'settings-enforcement-'.str()->random(8),
        'agency_id' => $agency->id,
        'uploaded_by' => $uploader->id,
        'title' => 'Settings Enforcement Research',
        'abstract' => 'A platform settings enforcement fixture.',
        'authors' => ['RIKMS Tester'],
        'publication_year' => 2026,
        'category' => 'Governance',
        'sdgs' => ['SDG 16'],
        'keywords' => ['settings'],
        'status' => $status,
        'access_level' => 'restricted',
        'published_at' => $status === 'published' ? now() : null,
    ]);
}

test('platform settings service casts values safely and invalidates cache', function () {
    platformSettingsSet(PlatformSettingsService::ACCESS_REQUESTS_ENABLED, true);

    $service = app(PlatformSettingsService::class);

    expect($service->boolean(PlatformSettingsService::ACCESS_REQUESTS_ENABLED))->toBeTrue();

    PlatformSetting::query()
        ->where('key', PlatformSettingsService::ACCESS_REQUESTS_ENABLED)
        ->update(['value' => 'false']);

    expect($service->boolean(PlatformSettingsService::ACCESS_REQUESTS_ENABLED))->toBeTrue();

    $service->forgetCache();

    expect($service->boolean(PlatformSettingsService::ACCESS_REQUESTS_ENABLED))->toBeFalse();

    PlatformSetting::query()
        ->where('key', PlatformSettingsService::ACCESS_REQUESTS_ENABLED)
        ->update(['value' => 'not-a-boolean']);

    $service->forgetCache();

    expect($service->boolean(PlatformSettingsService::ACCESS_REQUESTS_ENABLED, true))->toBeTrue();
});

test('legacy notification preferences take effect only after a new settings write', function () {
    $key = PlatformSettingsService::EMAIL_NOTIFICATIONS;
    platformSettingsSet($key, false);
    $admin = platformSettingsUser('super_admin', null, true);
    $endpoint = '/api/admin/platform-settings/bulk-update';

    expect(app(PlatformSettingsService::class)->optionalEmailEnabled())->toBeTrue();

    $this->actingAs($admin)->postJson($endpoint, ['settings' => [$key => false]])
        ->assertOk()
        ->assertJsonPath('data.0.effective_value', false);

    expect(app(PlatformSettingsService::class)->optionalEmailEnabled())->toBeFalse();

    $this->postJson($endpoint, ['settings' => [$key => true]])->assertOk();

    expect(app(PlatformSettingsService::class)->optionalEmailEnabled())->toBeTrue();
});

test('the access-request notification switch suppresses alerts without blocking submissions', function () {
    Illuminate\Support\Facades\Notification::fake();
    $agency = platformSettingsAgency('notification-policy-agency');
    $agencyAdmin = platformSettingsUser('agency_admin', $agency);
    $research = platformSettingsResearch($agency, $agencyAdmin, 'published');
    $research->forceFill([
        'research_owner_email' => 'owner@example.test',
        'notify_owner_access_requests' => true,
        'send_owner_copy_to_admin' => true,
    ])->save();
    $admin = platformSettingsUser('super_admin', null, true);
    $this->actingAs($admin)->postJson('/api/admin/platform-settings/bulk-update', [
        'settings' => [PlatformSettingsService::ACCESS_REQUEST_NOTIFICATIONS => false],
    ])->assertOk();

    $this->postJson("/api/public/research/{$research->slug}/access-requests", [
        'requester_name' => 'Public Researcher',
        'requester_email' => 'requester@example.test',
        'requester_purpose' => 'Policy analysis for a regional knowledge-sharing study.',
    ])->assertCreated();

    expect(AccessRequest::where('requester_email', 'requester@example.test')->exists())->toBeTrue()
        ->and(Notification::where('type', 'access_request.submitted')->exists())->toBeFalse();
    Illuminate\Support\Facades\Notification::assertSentOnDemandTimes(ResearchOwnerAccessRequestNotification::class, 0);
});

test('the weekly digest switch prevents new dispatches and delivery of queued digests', function () {
    $admin = platformSettingsUser('super_admin', null, true);
    $this->actingAs($admin)->postJson('/api/admin/platform-settings/bulk-update', [
        'settings' => [PlatformSettingsService::WEEKLY_DIGEST => false],
    ])->assertOk();

    $this->artisan('agency:send-scheduled-notifications weekly')
        ->expectsOutput('weekly agency emails are disabled in Platform Settings.')
        ->assertSuccessful();

    $agency = platformSettingsAgency('notification-digest-agency');
    $recipient = platformSettingsUser('agency_admin', $agency);
    $recipient->forceFill(['notification_preferences' => ['weeklyDigest' => true]])->save();
    $digest = new WeeklyAgencyDigestNotification(['agencyId' => $agency->id]);

    expect($digest->shouldSend($recipient))->toBeFalse();
    $this->postJson('/api/admin/platform-settings/bulk-update', [
        'settings' => [PlatformSettingsService::WEEKLY_DIGEST => true],
    ])->assertOk();
    expect($digest->shouldSend($recipient))->toBeTrue();
});

test('unknown and invalid platform setting updates are rejected', function () {
    $admin = platformSettingsUser('super_admin', null, true);

    $this->actingAs($admin)
        ->postJson('/api/admin/platform-settings/bulk-update', [
            'settings' => ['unknown.setting' => true],
        ])
        ->assertUnprocessable();

    $this->actingAs($admin)
        ->postJson('/api/admin/platform-settings/bulk-update', [
            'settings' => [PlatformSettingsService::UPLOAD_MAX_FILE_SIZE_MB => 0],
        ])
        ->assertUnprocessable();
});

test('maintenance mode requires an explicit confirmation when being enabled', function () {
    $admin = platformSettingsUser('super_admin', null, true);

    $this->actingAs($admin)
        ->postJson('/api/admin/platform-settings/bulk-update', [
            'settings' => [PlatformSettingsService::MAINTENANCE_ENABLED => true],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['confirm_maintenance_mode']);

    $this->actingAs($admin)
        ->postJson('/api/admin/platform-settings/bulk-update', [
            'settings' => [PlatformSettingsService::MAINTENANCE_ENABLED => true],
            'confirm_maintenance_mode' => true,
        ])
        ->assertOk();

    expect(app(PlatformSettingsService::class)->maintenanceEnabled())->toBeTrue();
});

test('platform logo settings reject executable URLs and svg uploads', function () {
    $admin = platformSettingsUser('super_admin', null, true);

    $this->actingAs($admin)
        ->postJson('/api/admin/platform-settings/bulk-update', [
            'settings' => ['site.logo_url' => 'javascript:alert(1)'],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['settings.site.logo_url']);

    $this->actingAs($admin)
        ->post('/api/admin/platform-settings/logo', [
            'logo' => UploadedFile::fake()->createWithContent(
                'unsafe.svg',
                '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            ),
        ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['logo']);
});

test('research upload types remain PDF only when legacy preferences exist', function () {
    $key = PlatformSettingsService::UPLOAD_ALLOWED_FILE_TYPES;
    platformSettingsSet($key, ['PDF', 'DOCX'], 'json');
    $admin = platformSettingsUser('super_admin', null, true);

    expect(app(PlatformSettingsService::class)->effectiveValue($key))->toBe(['PDF']);

    $this->actingAs($admin)
        ->postJson('/api/admin/platform-settings/bulk-update', ['settings' => [$key => ['PDF', 'DOCX']]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['settings.'.$key]);
});

test('maintenance mode requires a nonblank notice across both update routes', function () {
    $admin = platformSettingsUser('super_admin', null, true);
    $enabled = PlatformSettingsService::MAINTENANCE_ENABLED;
    $notice = PlatformSettingsService::MAINTENANCE_NOTICE_TEXT;

    $this->actingAs($admin)
        ->postJson('/api/admin/platform-settings/bulk-update', [
            'settings' => [$enabled => true, $notice => '   '],
            'confirm_maintenance_mode' => true,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['settings.'.$notice]);

    platformSettingsSet($enabled, true);
    platformSettingsSet($notice, 'Scheduled maintenance.', 'string');
    $setting = PlatformSetting::query()->where('key', $notice)->firstOrFail();

    $this->patchJson("/api/admin/platform-settings/{$setting->id}", ['value' => '   '])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['settings.'.$notice]);

    expect($setting->fresh()->value)->toBe('Scheduled maintenance.');
});

test('saving a logo as part of a settings update stores it only after validation and version checks', function () {
    Storage::fake('public');
    $admin = platformSettingsUser('super_admin', null, true);
    $save = fn (array $settings, array $versions = []) => $this->actingAs($admin)
        ->post('/api/admin/platform-settings/bulk-update', [
            'payload' => json_encode(['settings' => $settings, 'expected_versions' => $versions]),
            'logo' => UploadedFile::fake()->image('platform-logo.png', 128, 128),
        ], ['Accept' => 'application/json']);

    $save(['site.logo_url' => null, 'uploads.max_file_size_mb' => 0])->assertUnprocessable();
    $save(['site.logo_url' => null], ['site.logo_url' => str_repeat('a', 64)])->assertStatus(409);
    expect(Storage::disk('public')->files('platform/logos'))->toBe([]);

    $save(['site.logo_url' => null], ['site.logo_url' => null])->assertOk();
    $files = Storage::disk('public')->files('platform/logos');
    expect($files)->toHaveCount(1);
    expect(PlatformSetting::query()->where('key', 'site.logo_url')->value('value'))
        ->toBe(Storage::disk('public')->url($files[0]));
});

test('stale platform settings cannot overwrite a newer administrator update', function () {
    $admin = platformSettingsUser('super_admin', null, true);
    platformSettingsSet('site.name', 'Original Name', 'string');
    $setting = PlatformSetting::query()->where('key', 'site.name')->firstOrFail();
    $staleVersion = hash('sha256', implode("\0", [
        $setting->key,
        $setting->value,
        $setting->type,
        $setting->updated_at->toISOString(),
    ]));

    $this->actingAs($admin)
        ->postJson('/api/admin/platform-settings/bulk-update', [
            'settings' => ['site.name' => 'First Administrator'],
            'expected_versions' => ['site.name' => $staleVersion],
        ])
        ->assertOk();

    $this->actingAs($admin)
        ->postJson('/api/admin/platform-settings/bulk-update', [
            'settings' => ['site.name' => 'Stale Administrator'],
            'expected_versions' => ['site.name' => $staleVersion],
        ])
        ->assertStatus(409)
        ->assertJsonPath('message', 'Platform settings changed while you were editing. Refresh before saving again.');

    expect(PlatformSetting::query()->where('key', 'site.name')->value('value'))
        ->toBe('First Administrator');
});

test('bulk update version checks must exactly correspond to updated writable settings', function () {
    $admin = platformSettingsUser('super_admin', null, true);
    platformSettingsSet('site.name', 'Original Name', 'string');
    platformSettingsSet('site.short_name', 'RIKMS', 'string');
    $settings = PlatformSetting::query()
        ->whereIn('key', ['site.name', 'site.short_name'])
        ->get()
        ->keyBy('key');
    $version = function (PlatformSetting $setting): string {
        return hash('sha256', implode("\0", [
            $setting->key,
            $setting->value,
            $setting->type,
            $setting->updated_at->toISOString(),
        ]));
    };

    $this->actingAs($admin)
        ->postJson('/api/admin/platform-settings/bulk-update', [
            'settings' => ['site.name' => 'Updated Name'],
            'expected_versions' => [
                'site.name' => $version($settings['site.name']),
                'site.short_name' => $version($settings['site.short_name']),
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['expected_versions']);

    $this->actingAs($admin)
        ->postJson('/api/admin/platform-settings/bulk-update', [
            'settings' => ['backup.status' => 'completed'],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['settings.backup.status']);
});

test('disabled public access requests reject submissions without records or notifications', function () {
    platformSettingsSet(PlatformSettingsService::ACCESS_REQUESTS_ENABLED, false);

    $agency = platformSettingsAgency('settings-access-disabled');
    $agencyAdmin = platformSettingsUser('agency_admin', $agency);
    $research = platformSettingsResearch($agency, $agencyAdmin, 'published');

    $this->postJson("/api/public/research/{$research->slug}/access-requests", [
        'requester_name' => 'Public Researcher',
        'requester_email' => 'disabled-access@example.test',
        'requester_purpose' => 'Policy analysis for a regional knowledge-sharing study.',
    ])
        ->assertStatus(503)
        ->assertJsonPath('errors.code', 'PUBLIC_ACCESS_REQUESTS_DISABLED');

    expect(AccessRequest::query()->where('requester_email', 'disabled-access@example.test')->exists())->toBeFalse();
    expect(Notification::query()->where('type', 'access_request.submitted')->exists())->toBeFalse();

    $this->getJson('/api/public/platform-settings')
        ->assertOk()
        ->assertJsonPath('data.access_requests_enabled', false);
});

test('configured upload limit is enforced by request validation', function () {
    Bus::fake();
    Storage::fake('local');
    platformSettingsSet(PlatformSettingsService::UPLOAD_MAX_FILE_SIZE_MB, 1, 'integer');

    $agency = platformSettingsAgency('settings-upload-limit');
    $agencyAdmin = platformSettingsUser('agency_admin', $agency);
    $research = platformSettingsResearch($agency, $agencyAdmin);

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/research/{$research->id}/files", [
            'file' => testPdfUpload('too-large.pdf', 2048),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['file']);

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/research/{$research->id}/files", [
            'file' => testPdfUpload('small.pdf', 512),
        ])
        ->assertCreated();
});

test('disabled ai processing stores uploads but dispatches no ai jobs', function () {
    Bus::fake();
    Storage::fake('local');
    platformSettingsSet(PlatformSettingsService::AI_PROCESSING_ENABLED, false);

    $agency = platformSettingsAgency('settings-ai-disabled');
    $agencyAdmin = platformSettingsUser('agency_admin', $agency);
    $research = platformSettingsResearch($agency, $agencyAdmin);

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/research/{$research->id}/files", [
            'file' => testPdfUpload('ai-disabled.pdf', 128),
        ])
        ->assertCreated();

    $file = ResearchFile::query()->where('research_id', $research->id)->firstOrFail();

    expect($file->metadata['ai_processing']['pdf_parsing']['status'])->toBe('skipped')
        ->and($file->metadata['ai_processing']['ai_metadata']['status'])->toBe('skipped')
        ->and($file->metadata['ai_processing']['sdg_classification']['status'])->toBe('skipped');

    Bus::assertNotDispatched(ParsePdfDocumentJob::class);
    Bus::assertNotDispatched(ExtractResearchMetadataJob::class);
    Bus::assertNotDispatched(ClassifyResearchSdgJob::class);

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/research/{$research->id}/ai-results/process")
        ->assertStatus(503)
        ->assertJsonPath('errors.code', 'AI_PROCESSING_DISABLED');
});

test('super admin mfa setting follows environment floor precedence', function () {
    config(['rikms.security.force_super_admin_mfa' => false]);
    platformSettingsSet(PlatformSettingsService::REQUIRE_SUPER_ADMIN_MFA, false);

    $admin = platformSettingsUser('super_admin');

    $this->actingAs($admin)
        ->getJson('/api/admin/platform-settings?per_page=100')
        ->assertOk();

    platformSettingsSet(PlatformSettingsService::REQUIRE_SUPER_ADMIN_MFA, true);

    $this->actingAs($admin)
        ->getJson('/api/admin/platform-settings?per_page=100')
        ->assertForbidden();

    platformSettingsSet(PlatformSettingsService::REQUIRE_SUPER_ADMIN_MFA, false);
    config(['rikms.security.force_super_admin_mfa' => true]);

    $this->actingAs($admin)
        ->getJson('/api/admin/platform-settings?per_page=100')
        ->assertForbidden();
});

test('application maintenance mode blocks normal routes and keeps recovery routes available', function () {
    platformSettingsSet(PlatformSettingsService::MAINTENANCE_ENABLED, true);
    platformSettingsSet(PlatformSettingsService::MAINTENANCE_NOTICE_TEXT, 'Maintenance window in progress.', 'string');

    $this->get('/browse-research')
        ->assertStatus(503)
        ->assertSee('Maintenance window in progress.');

    $this->getJson('/api/public/research')
        ->assertStatus(503)
        ->assertJsonPath('errors.code', 'PLATFORM_MAINTENANCE');

    $this->get('/up')->assertOk();
    $this->get('/admin/login')->assertOk();
});
