<?php

use App\Models\AccessRequest;
use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\Research;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Services\PrivilegedCredentialSessions;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Storage;

function agencyPortalApiAgency(): Agency
{
    $suffix = str()->random(6);

    return Agency::create([
        'slug' => 'agency-portal-api-'.$suffix,
        'name' => 'Agency Portal API '.$suffix,
        'short_name' => 'APA-'.$suffix,
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

function agencyPortalApiUser(Agency $agency): User
{
    return User::factory()->create([
        'agency_id' => $agency->id,
        'role' => 'agency_admin',
        'status' => 'active',
    ]);
}

test('an agency profile reports duplicate agency names on their form fields', function () {
    $agency = agencyPortalApiAgency();
    $other = agencyPortalApiAgency();
    $this->actingAs(agencyPortalApiUser($agency))
        ->patchJson('/api/agency/profile', [
            'agencyName' => $other->name,
            'agencyShortName' => $other->short_name,
            'agencyDescription' => 'A description.',
            'agencyWebsite' => 'https://agency.example.test',
            'agencyContactEmail' => 'agency@example.test',
            'agencyOfficeAddress' => 'Davao City',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['agencyName', 'agencyShortName']);

    $this->assertDatabaseHas('agencies', ['id' => $agency->id, 'name' => $agency->name, 'short_name' => $agency->short_name]);
});

test('agency profile settings and analytics endpoints are database backed', function () {
    $agency = agencyPortalApiAgency();
    $user = agencyPortalApiUser($agency);

    $research = Research::create([
        'slug' => 'agency-portal-api-research-'.str()->random(6),
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'title' => 'Database Backed Agency Research',
        'abstract' => 'A real API-backed agency research record.',
        'authors' => ['Agency Tester'],
        'publication_year' => 2026,
        'category' => 'Public Governance',
        'sdgs' => ['SDG 16'],
        'keywords' => ['agency api'],
        'status' => 'published',
        'access_level' => 'public',
        'downloads' => 7,
    ]);

    AccessRequest::create([
        'research_id' => $research->id,
        'agency_id' => $agency->id,
        'requester_name' => 'Research User',
        'requester_email' => 'researcher@example.test',
        'purpose' => 'Validation',
        'status' => 'pending',
    ]);

    $this->actingAs($user)
        ->getJson('/api/agency/profile')
        ->assertOk()
        ->assertJsonPath('data.id', (string) $agency->id)
        ->assertJsonPath('data.logoUrl', null)
        ->assertJsonPath('data.researchSummary.totalResearchPublications', 1);

    $this->actingAs($user)
        ->patchJson('/api/agency/profile', [
            'agencyName' => 'Updated Agency Portal API',
            'agencyShortName' => 'UAPA',
            'agencyDescription' => 'Updated from the agency profile API.',
            'agencyWebsite' => 'https://agency.example.test',
            'agencyContactEmail' => 'agency@example.test',
            'agencyOfficeAddress' => 'Davao City',
        ])
        ->assertOk()
        ->assertJsonPath('data.shortName', 'UAPA');

    $user->update(['notification_preferences' => ['browserNotifications' => true]]);

    $this->actingAs($user)
        ->getJson('/api/agency/settings')
        ->assertOk()
        ->assertJsonPath('data.account.emailAddress', $user->email)
        ->assertJsonMissingPath('data.notifications.browserNotifications');

    $preferences = [
        'notifyNewAccessRequests' => true,
        'notifyRequestApprovalsDenials' => true,
        'notifyNewResearchUploads' => false,
        'weeklyDigest' => true,
        'monthlyAnalyticsReport' => false,
    ];

    $this->actingAs($user)
        ->patchJson('/api/agency/settings/notifications', $preferences)
        ->assertOk()
        ->assertJsonPath('data.notifyNewResearchUploads', false)
        ->assertJsonMissingPath('data.browserNotifications');

    $this->patchJson('/api/agency/settings/notifications', $preferences + ['browserNotifications' => false])
        ->assertOk()->assertJsonMissingPath('data.browserNotifications');
    $this->patchJson('/api/agency/settings/notifications', $preferences + ['browserNotifications' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('browserNotifications');

    expect($user->fresh()->notification_preferences)->toEqual($preferences);
    $notificationAudit = AuditLog::query()->where('event', 'agency.notification_settings.updated')->first();
    expect($notificationAudit)->not->toBeNull()
        ->and($notificationAudit->old_values)->toBeArray()
        ->and($notificationAudit->new_values['notifyNewResearchUploads'])->toBeFalse()
        ->and($notificationAudit->metadata['changed_keys'])->toContain('notifyNewResearchUploads');

    $this->actingAs($user)
        ->patchJson('/api/agency/settings/account', [
            'fullName' => 'Updated Agency Admin',
            'emailAddress' => $user->email,
        ])
        ->assertOk()
        ->assertJsonPath('data.fullName', 'Updated Agency Admin');

    expect($user->fresh()->email_verified_at)->not->toBeNull();

    $this->actingAs($user)
        ->postJson('/api/agency/settings/password', [
            'currentPassword' => 'password',
            'newPassword' => 'NewSecurePassword123!',
            'newPassword_confirmation' => 'NewSecurePassword123!',
        ])
        ->assertOk()
        ->assertJsonPath('data.success', true);

    expect(Hash::check('NewSecurePassword123!', $user->fresh()->password))->toBeTrue();

    $user->forceFill([
        'security_preferences' => [
            'twoFactorEnabled' => true,
            'sessionTimeout' => 45,
        ],
    ])->save();

    $this->actingAs($user)
        ->getJson('/api/agency/settings')
        ->assertOk()
        ->assertJsonPath('data.security.twoFactorEnabled', false)
        ->assertJsonPath('data.security.sessionTimeout', 45);

    $this->actingAs($user)
        ->patchJson('/api/agency/settings/security', [
            'sessionTimeout' => 20,
        ])
        ->assertOk()
        ->assertJsonPath('data.twoFactorEnabled', false)
        ->assertJsonPath('data.sessionTimeout', 20);

    expect($user->fresh()->security_preferences)->toBe(['sessionTimeout' => 20]);

    $this->actingAs($user)
        ->postJson('/api/agency/settings/deactivation-request')
        ->assertOk()
        ->assertJsonPath('data.status', 'submitted');

    expect($user->fresh()->deactivation_requested_at)->not->toBeNull()
        ->and(AuditLog::query()->where('event', 'agency.deactivation_requested')->exists())->toBeTrue();

    $this->actingAs($user)
        ->getJson('/api/agency/analytics')
        ->assertOk()
        ->assertJsonPath('data.summaryMetrics.0.value', 1)
        ->assertJsonPath('data.accessRequestBreakdown.pending', 1)
        ->assertJsonPath('data.records.0.title', 'Database Backed Agency Research');
});

test('agency notifications support scoped server pagination search and category filters', function () {
    $this->freezeTime();

    $agency = agencyPortalApiAgency();
    $user = agencyPortalApiUser($agency);
    $otherAgency = agencyPortalApiAgency();

    foreach (range(1, 13) as $index) {
        Notification::query()->create([
            'user_id' => $user->id,
            'agency_id' => $agency->id,
            'type' => $index <= 3 ? 'access_request.submitted' : 'research.created',
            'title' => $index === 8 ? 'Needle notification' : "Notification {$index}",
            'message' => "Agency notification message {$index}",
            'action_url' => $index <= 4 ? "/agency/notifications/{$index}" : null,
            'read_at' => $index === 1 ? now() : null,
            'status' => $index === 1 ? 'read' : 'unread',
        ]);
    }

    Notification::query()->create([
        'agency_id' => $otherAgency->id,
        'type' => 'research.created',
        'title' => 'Other agency notification',
        'message' => 'This notification must not leak.',
        'status' => 'unread',
    ]);

    $this->actingAs($user)
        ->getJson('/api/agency/notifications?per_page=5&page=2')
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('data.0.title', 'Needle notification')
        ->assertJsonPath('data.4.title', 'Notification 4')
        ->assertJsonPath('meta.pagination.current_page', 2)
        ->assertJsonPath('meta.pagination.per_page', 5)
        ->assertJsonPath('meta.pagination.total', 13)
        ->assertJsonPath('meta.pagination.last_page', 3)
        ->assertJsonPath('meta.notification_counts.total', 13)
        ->assertJsonPath('meta.notification_counts.unread', 12)
        ->assertJsonPath('meta.notification_counts.actionable', 4);

    $this->actingAs($user)
        ->getJson('/api/agency/notifications?category=access-request&per_page=10')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('meta.pagination.total', 3);

    $this->actingAs($user)
        ->getJson('/api/agency/notifications?search=Needle&per_page=10')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.title', 'Needle notification');
});

test('agency logo upload replaces removes and audits public files', function () {
    Storage::fake('public');

    $agency = agencyPortalApiAgency();
    $user = agencyPortalApiUser($agency);

    Storage::disk('public')->put('agency-logos/old-logo.png', 'old logo');
    $agency->update(['logo_path' => 'agency-logos/old-logo.png']);

    $this->actingAs($user)
        ->post('/api/agency/profile/logo', [
            'logo' => UploadedFile::fake()->image('new-logo.png', 512, 512),
        ])
        ->assertCreated()
        ->assertJsonPath('data.fileName', 'new-logo.png')
        ->assertJsonPath('data.logo_url', $agency->fresh()->logo_url);

    $agency->refresh();

    expect($agency->logo_path)->not->toBeNull()
        ->and($agency->logo_path)->toStartWith("agency-logos/{$agency->id}/")
        ->and($agency->logo_url)->toContain("/storage/agency-logos/{$agency->id}/")
        ->and(Storage::disk('public')->exists('agency-logos/old-logo.png'))->toBeFalse()
        ->and(Storage::disk('public')->allFiles('agency-logos'))->toHaveCount(1)
        ->and(AuditLog::query()->where('event', 'agency.logo_uploaded')->exists())->toBeTrue();

    $this->actingAs($user)
        ->deleteJson('/api/agency/profile/logo')
        ->assertOk()
        ->assertJsonPath('data.success', true)
        ->assertJsonPath('data.logoUrl', null)
        ->assertJsonPath('data.logo_url', null);

    expect($agency->fresh()->logo_path)->toBeNull()
        ->and(Storage::disk('public')->allFiles('agency-logos'))->toHaveCount(0)
        ->and(AuditLog::query()->where('event', 'agency.logo_removed')->exists())->toBeTrue();
});

test('agency logo upload rejects invalid and oversized files', function () {
    Storage::fake('public');

    $agency = agencyPortalApiAgency();
    $user = agencyPortalApiUser($agency);

    $this->actingAs($user)
        ->post('/api/agency/profile/logo', [
            'logo' => UploadedFile::fake()->create('agency-logo.pdf', 12, 'application/pdf'),
        ], ['Accept' => 'application/json'])
        ->assertStatus(415)
        ->assertJsonValidationErrors('logo');

    $this->actingAs($user)
        ->post('/api/agency/profile/logo', [
            'logo' => UploadedFile::fake()->image('huge-logo.png', 512, 512)->size(2049),
        ], ['Accept' => 'application/json'])
        ->assertStatus(413)
        ->assertJsonValidationErrors('logo');

    expect($agency->fresh()->logo_path)->toBeNull()
        ->and(Storage::disk('public')->allFiles('agency-logos'))->toHaveCount(0);
});

test('authenticated agency admin data includes current agency logo url', function () {
    $agency = agencyPortalApiAgency();
    $user = agencyPortalApiUser($agency);

    $agency->update(['logo_path' => "agency-logos/{$agency->id}/auth-logo.png"]);

    $this->actingAs($user)
        ->getJson('/api/auth/user')
        ->assertOk()
        ->assertJsonPath('data.agency.logo_path', "agency-logos/{$agency->id}/auth-logo.png")
        ->assertJsonPath('data.agency.logo_url', $agency->fresh()->logo_url);
});

test('agency profile photo upload replaces old public file and is audited', function () {
    Storage::fake('public');

    $agency = agencyPortalApiAgency();
    $user = agencyPortalApiUser($agency);
    $oldPhotoUrl = 'profile-photos/old-photo.png';

    Storage::disk('public')->put('profile-photos/old-photo.png', 'old photo');
    $user->update(['profile_photo_path' => $oldPhotoUrl]);

    $this->actingAs($user)
        ->post('/api/agency/settings/profile-photo', [
            'photo' => UploadedFile::fake()->image('new-photo.jpg', 120, 120),
        ])
        ->assertCreated()
        ->assertJsonPath('data.fileName', 'new-photo.jpg');

    $user->refresh();

    expect($user->profile_photo_path)->not->toBeNull()
        ->and($user->profile_photo_path)->toStartWith("profile-photos/{$user->id}/")
        ->and(Storage::disk('public')->exists('profile-photos/old-photo.png'))->toBeFalse()
        ->and(Storage::disk('public')->allFiles('profile-photos'))->toHaveCount(1)
        ->and(AuditLog::query()->where('event', 'agency.profile_photo_uploaded')->exists())->toBeTrue();
});

test('agency email change requires password clears verification sends notice and is audited', function () {
    NotificationFacade::fake();
    $user = agencyPortalApiUser(agencyPortalApiAgency());
    $originalVerifiedAt = $user->email_verified_at;

    $this->actingAs($user)->patchJson('/api/agency/settings/account', [
        'fullName' => 'Name   Only',
        'emailAddress' => $user->email,
    ])->assertOk()->assertJsonPath('data.fullName', 'Name Only');
    expect($user->fresh()->email_verified_at?->equalTo($originalVerifiedAt))->toBeTrue()
        ->and($user->fresh()->first_name)->toBe('Name')
        ->and($user->fresh()->last_name)->toBe('Only');

    $this->actingAs($user)->patchJson('/api/agency/settings/account', [
        'fullName' => 'Changed Email',
        'emailAddress' => 'changed-email@example.test',
    ])->assertUnprocessable()->assertJsonValidationErrors('currentPassword');

    $this->actingAs($user)->patchJson('/api/agency/settings/account', [
        'fullName' => 'Changed Email',
        'emailAddress' => 'changed-email@example.test',
        'currentPassword' => 'wrong-password',
    ])->assertUnprocessable()->assertJsonValidationErrors('currentPassword');

    $this->actingAs($user)->patchJson('/api/agency/settings/account', [
        'fullName' => 'Changed Email',
        'emailAddress' => 'changed-email@example.test',
        'currentPassword' => 'password',
    ])->assertOk()->assertJsonPath('data.email_verification_required', true);

    expect($user->fresh()->email_verified_at)->toBeNull()
        ->and(AuditLog::where('event', 'agency.account.email_changed')->exists())->toBeTrue();
    NotificationFacade::assertSentTo($user, VerifyEmail::class);
    $this->actingAs($user)->getJson('/api/agency/settings')->assertForbidden();
});

test('agency account and password updates share a credential request limit', function () {
    $user = agencyPortalApiUser(agencyPortalApiAgency());
    $this->actingAs($user);

    foreach (range(1, 5) as $_) {
        $this->postJson('/api/agency/settings/password', [])->assertUnprocessable();
    }

    $this->patchJson('/api/agency/settings/account', [
        'fullName' => 'Throttled Name',
        'emailAddress' => $user->email,
    ])->assertTooManyRequests()->assertHeader('Retry-After');
    $this->postJson('/api/agency/settings/password', [])->assertTooManyRequests();
    $this->putJson(route('user-password.update'), [])->assertTooManyRequests();
    $this->patchJson(route('profile.update'), [])->assertTooManyRequests();

    expect($user->fresh()->name)->toBe($user->name);
    expect(SecurityEvent::query()->where('user_id', $user->id)
        ->where('event_type', 'credential_operation.rate_limited')->count())->toBe(1);
});

test('shared profile settings sync agency admin names and direct email changes to the agency portal', function () {
    $user = agencyPortalApiUser(agencyPortalApiAgency());
    $this->actingAs($user)->patchJson(route('profile.update'), [
        'name' => 'Sam',
        'email' => $user->email,
    ])->assertRedirect(route('profile.edit'));
    $this->patchJson(route('profile.update'), [
        'name' => 'Sam',
        'email' => 'profile-new-address@example.test',
    ])->assertUnprocessable()->assertJsonValidationErrors('email');

    $saved = $user->fresh();
    expect($saved->name)->toBe('Sam')
        ->and($saved->first_name)->toBe('Sam')
        ->and($saved->last_name)->toBeNull()
        ->and($saved->email)->toBe($user->email);
});

test('agency profile photos reject svg and can be removed safely', function () {
    Storage::fake('public');
    $user = agencyPortalApiUser(agencyPortalApiAgency());

    $this->actingAs($user)->post('/api/agency/settings/profile-photo', [
        'photo' => UploadedFile::fake()->create('unsafe.svg', 2, 'image/svg+xml'),
    ], ['Accept' => 'application/json'])->assertStatus(415)->assertJsonValidationErrors('photo');
    expect(Storage::disk('public')->allFiles('profile-photos'))->toBeEmpty();

    $this->actingAs($user)->post('/api/agency/settings/profile-photo', [
        'photo' => UploadedFile::fake()->image('safe.png', 100, 100),
    ])->assertCreated();
    $path = $user->fresh()->profile_photo_path;
    Storage::disk('public')->delete($path);
    $this->actingAs($user)->deleteJson('/api/agency/settings/profile-photo')->assertOk();
    expect($user->fresh()->profile_photo_path)->toBeNull();
});

test('password change revokes other sessions and records security activity', function () {
    config(['session.driver' => 'database', 'sanctum.stateful' => ['localhost']]);
    $user = agencyPortalApiUser(agencyPortalApiAgency());
    DB::table('sessions')->insert([
        'id' => 'other-password-session', 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
        'user_agent' => 'Test', 'payload' => '', 'last_activity' => now()->timestamp,
    ]);

    $this->actingAs($user)
        ->withHeader('Origin', 'http://localhost')
        ->withSession([
            '_token' => 'agency-settings-csrf',
            auth()->guard('web')->getName() => $user->id,
        ]);
    $sessionId = session()->getId();

    $response = $this->postJson('/api/agency/settings/password', [
        'currentPassword' => 'password',
        'newPassword' => 'NewSecurePassword123!',
        'newPassword_confirmation' => 'NewSecurePassword123!',
    ])->assertOk()->assertJsonMissingPath('data.password');

    expect(session()->getId())->not->toBe($sessionId)
        ->and(session()->token())->toBe('agency-settings-csrf')
        ->and(session()->get(PrivilegedCredentialSessions::SESSION_KEY))
        ->toBe($user->fresh()->credential_session_version);

    expect(DB::table('sessions')->where('id', 'other-password-session')->exists())->toBeFalse()
        ->and(AuditLog::where('event', 'agency.account.password_changed')->exists())->toBeTrue()
        ->and(SecurityEvent::where('event_type', 'password.changed')->exists())->toBeTrue()
        ->and(Notification::where('type', 'security.password_changed')->exists())->toBeTrue();

    $sessionCookie = config('session.cookie');
    auth()->forgetGuards();
    auth()->shouldUse('web');
    $this->withUnencryptedCookie($sessionCookie, $response->getCookie($sessionCookie, false)->getValue())
        ->withCredentials()
        ->getJson('/api/agency/notifications?category=settings')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'security.password_changed');
});

test('agency settings reports confirmed two factor state from fortify fields', function () {
    $agency = agencyPortalApiAgency();
    $user = User::factory()->withTwoFactor()->create([
        'agency_id' => $agency->id,
        'role' => 'agency_admin',
        'status' => 'active',
        'security_preferences' => ['sessionTimeout' => 30],
    ]);

    $this->actingAs($user)
        ->getJson('/api/agency/settings')
        ->assertOk()
        ->assertJsonPath('data.security.twoFactorEnabled', true);
});

test('failed password change notification rolls back credentials and session revocation', function () {
    config(['session.driver' => 'database']);
    $user = agencyPortalApiUser(agencyPortalApiAgency());
    DB::table('sessions')->insert([
        'id' => 'rollback-password-session', 'user_id' => $user->id,
        'payload' => '', 'last_activity' => now()->timestamp,
    ]);
    Event::listen('eloquent.creating: '.Notification::class, function (): void {
        throw new RuntimeException('Notification write failed.');
    });

    $this->actingAs($user)->postJson('/api/agency/settings/password', [
        'currentPassword' => 'password',
        'newPassword' => 'NewSecurePassword123!',
        'newPassword_confirmation' => 'NewSecurePassword123!',
    ])->assertServerError();

    expect(Hash::check('password', $user->fresh()->password))->toBeTrue();
    $this->assertDatabaseHas('sessions', ['id' => 'rollback-password-session']);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'agency.account.password_changed']);
});

test('agency admin can revoke only their own non-current settings sessions', function () {
    config(['session.driver' => 'database']);

    $agency = agencyPortalApiAgency();
    $user = agencyPortalApiUser($agency);
    $otherUser = agencyPortalApiUser($agency);

    DB::table('sessions')->insert([
        [
            'id' => 'owned-session',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome',
            'payload' => '',
            'last_activity' => now()->timestamp,
        ],
        [
            'id' => 'other-session',
            'user_id' => $otherUser->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Mozilla/5.0 Firefox Windows',
            'payload' => '',
            'last_activity' => now()->timestamp,
        ],
    ]);

    $this->actingAs($user)
        ->getJson('/api/agency/settings')
        ->assertOk()
        ->assertJsonPath('data.security.activeSessions.0.operatingSystem', 'Android');

    $this->actingAs($user)
        ->deleteJson('/api/agency/settings/sessions/other-session')
        ->assertNotFound();

    expect(DB::table('sessions')->where('id', 'other-session')->exists())->toBeTrue();

    $this->actingAs($user)
        ->deleteJson('/api/agency/settings/sessions/owned-session')
        ->assertOk()
        ->assertJsonPath('data.id', 'owned-session');

    expect(DB::table('sessions')->where('id', 'owned-session')->exists())->toBeFalse()
        ->and(AuditLog::query()->where('event', 'agency_session.revoked')->exists())->toBeTrue();
});

test('agency session timeout preference expires stale web sessions', function () {
    $agency = agencyPortalApiAgency();
    $user = agencyPortalApiUser($agency);

    $user->forceFill([
        'security_preferences' => ['sessionTimeout' => 5],
    ])->save();

    $this->actingAs($user)
        ->withSession(['rikms_last_activity_at' => now()->subMinutes(6)->timestamp])
        ->get('/agency/settings')
        ->assertRedirect('/agency/login');

    $this->assertGuest();
});

test('agency notification preferences control access decisions and research upload alerts', function () {
    $agency = agencyPortalApiAgency();
    $mutedAdmin = agencyPortalApiUser($agency);
    $subscribedAdmin = agencyPortalApiUser($agency);

    $mutedAdmin->forceFill([
        'notification_preferences' => [
            'notifyRequestApprovalsDenials' => false,
            'notifyNewResearchUploads' => false,
        ],
    ])->save();

    $subscribedAdmin->forceFill([
        'notification_preferences' => [
            'notifyRequestApprovalsDenials' => true,
            'notifyNewResearchUploads' => true,
        ],
    ])->save();

    $research = Research::create([
        'slug' => 'agency-settings-preferences-'.str()->random(6),
        'agency_id' => $agency->id,
        'uploaded_by' => $mutedAdmin->id,
        'title' => 'Preference Controlled Research',
        'abstract' => 'A research record for notification preference coverage.',
        'authors' => ['Agency Tester'],
        'publication_year' => 2026,
        'category' => 'Public Governance',
        'sdgs' => ['SDG 16'],
        'keywords' => ['preferences'],
        'status' => 'published',
        'access_level' => 'restricted',
    ]);

    testRestrictedMainPdf($research);
    $accessRequest = AccessRequest::create([
        'research_id' => $research->id,
        'agency_id' => $agency->id,
        'requester_name' => 'Preference Tester',
        'requester_email' => 'preference-tester@example.test',
        'purpose' => 'Testing notifications',
        'status' => 'pending',
    ]);

    $this->actingAs($mutedAdmin)
        ->postJson("/api/agency/access-requests/{$accessRequest->id}/approve", [
            'decision_notes' => 'Approved for preference coverage.',
        ])
        ->assertOk();

    $this->assertDatabaseMissing('notifications', [
        'user_id' => $mutedAdmin->id,
        'type' => 'agency_access_request.approved',
    ]);
    $this->assertDatabaseHas('notifications', [
        'user_id' => $subscribedAdmin->id,
        'type' => 'agency_access_request.approved',
    ]);

    Notification::query()->delete();

    $this->actingAs($mutedAdmin)
        ->postJson('/api/agency/research', [
            'title' => 'Preference Controlled Upload',
            'abstract' => 'A new research upload notification preference test.',
            'authors' => ['Agency Tester'],
            'publication_year' => 2026,
            'category' => 'Public Governance',
            'sdgs' => ['SDG 16'],
            'keywords' => ['upload preference'],
            'access_level' => 'request_required',
        ])
        ->assertCreated();

    $this->assertDatabaseMissing('notifications', [
        'user_id' => $mutedAdmin->id,
        'type' => 'research.created',
    ]);
    $this->assertDatabaseHas('notifications', [
        'user_id' => $subscribedAdmin->id,
        'type' => 'research.created',
    ]);

    $privateNotification = Notification::query()
        ->where('user_id', $subscribedAdmin->id)
        ->where('type', 'research.created')
        ->sole();
    $sharedNotification = Notification::query()->create([
        'agency_id' => $agency->id,
        'type' => 'research.revision_requested',
        'title' => 'Shared revision notice',
        'message' => 'Available to agency admins.',
    ]);

    $this->getJson('/api/agency/notifications')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $sharedNotification->id)
        ->assertJsonPath('meta.notification_counts.unread', 1);
    $this->getJson('/api/agency/dashboard')
        ->assertOk()
        ->assertJsonPath('data.metrics.unread_notifications', 1);
    $this->postJson("/api/agency/notifications/{$privateNotification->id}/read")
        ->assertForbidden();
    $this->postJson("/api/agency/notifications/{$privateNotification->id}/unread")
        ->assertForbidden();
    $this->postJson('/api/agency/notifications/read-all')
        ->assertOk()
        ->assertJsonPath('data.updated_count', 1)
        ->assertJsonPath('data.unread_count', 0);

    $this->actingAs($subscribedAdmin)->getJson('/api/agency/notifications')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.notification_counts.unread', 2);
});

test('a failed upload notification write rolls back the research draft', function () {
    $user = agencyPortalApiUser(agencyPortalApiAgency());
    $failNotification = true;
    Event::listen('eloquent.creating: '.Notification::class, function () use (&$failNotification): void {
        if ($failNotification) {
            throw new RuntimeException('Notification write failed.');
        }
    });

    $payload = [
        'title' => 'Atomic research draft',
        'abstract' => 'Notification write failure coverage.',
        'authors' => ['Agency Tester'],
        'publication_year' => 2026,
        'category' => 'Public Governance',
        'sdgs' => ['SDG 16'],
        'keywords' => ['notifications'],
        'access_level' => 'request_required',
    ];

    $this->actingAs($user)->postJson('/api/agency/research', $payload)->assertServerError();
    $this->assertDatabaseMissing('research', ['title' => $payload['title']]);
    $this->assertDatabaseCount('notifications', 0);

    $failNotification = false;
    $this->postJson('/api/agency/research', $payload)->assertCreated();
    $this->assertDatabaseCount('notifications', 1);
});
