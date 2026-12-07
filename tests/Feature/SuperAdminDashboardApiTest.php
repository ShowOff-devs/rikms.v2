<?php

use App\Models\AccessRequest;
use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\Permission;
use App\Models\Research;
use App\Models\ResearchApproval;
use App\Models\ResearchFile;
use App\Models\Role;
use App\Models\SecurityEvent;
use App\Models\User;

function superAdminDashboardRole(string $slug): Role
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

function superAdminDashboardUser(string $role, ?Agency $agency = null): User
{
    $user = User::factory()->create([
        'agency_id' => $agency?->id,
        'role' => $role,
        'status' => 'active',
    ]);

    $user->roles()->syncWithoutDetaching([
        superAdminDashboardRole($role)->id => ['assigned_at' => now()],
    ]);

    if ($role === 'super_admin') {
        $user->forceFill([
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
        ])->save();
    }

    return $user;
}

function superAdminDashboardAgency(string $slug, string $status = 'active'): Agency
{
    return Agency::create([
        'slug' => $slug.'-'.str()->random(6),
        'name' => str($slug)->replace('-', ' ')->title()->toString(),
        'short_name' => str($slug)->upper()->limit(12, '')->toString(),
        'type' => 'Government Agency',
        'status' => $status,
    ]);
}

function superAdminDashboardResearch(Agency $agency, User $user, string $status): Research
{
    return Research::create([
        'slug' => $status.'-research-'.str()->random(6),
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'title' => str($status)->replace('_', ' ')->title().' Research',
        'abstract' => 'A database-backed dashboard research record.',
        'authors' => ['RIKMS Tester'],
        'publication_year' => 2026,
        'category' => 'Governance',
        'sdgs' => ['SDG 16'],
        'keywords' => ['dashboard'],
        'status' => $status,
        'access_level' => 'public',
    ]);
}

test('guest cannot access super admin dashboard api', function () {
    $this->getJson('/api/admin/dashboard')
        ->assertUnauthorized()
        ->assertJsonStructure(['message', 'errors']);
});

test('agency admin cannot access super admin dashboard api', function () {
    $agency = superAdminDashboardAgency('agency-admin-dashboard');
    $agencyAdmin = superAdminDashboardUser('agency_admin', $agency);

    $this->actingAs($agencyAdmin)
        ->getJson('/api/admin/dashboard')
        ->assertForbidden()
        ->assertJsonStructure(['message', 'errors']);
});

test('delegated dashboard access respects permissions for sensitive sections and blocks full exports', function () {
    $delegate = superAdminDashboardUser('dashboard_reviewer');
    $role = superAdminDashboardRole('dashboard_reviewer');
    $dashboard = Permission::firstOrCreate(['slug' => 'dashboard.view'], ['name' => 'Dashboard view', 'module' => 'dashboard']);
    $audit = Permission::firstOrCreate(['slug' => 'audit_logs.view'], ['name' => 'Audit logs view', 'module' => 'audit_logs']);
    $role->permissions()->syncWithoutDetaching([$dashboard->id]);

    AuditLog::create([
        'user_id' => $delegate->id,
        'event' => 'research.created',
        'metadata' => ['target' => 'Dashboard audit target'],
        'created_at' => now(),
    ]);

    $this->actingAs($delegate)->getJson('/api/admin/dashboard')
        ->assertOk()
        ->assertJsonPath('data.recent_audit_logs', [])
        ->assertJsonPath('data.pending_moderation_items', [])
        ->assertJsonPath('data.security_status', null)
        ->assertJsonMissingPath('data.metrics.total_security_events')
        ->assertJsonMissingPath('data.metrics.mfa_eligible_users')
        ->assertJsonMissingPath('data.metrics.pending_moderation_count');

    $role->permissions()->syncWithoutDetaching([$audit->id]);

    $this->actingAs($delegate->fresh())->getJson('/api/admin/dashboard')
        ->assertOk()
        ->assertJsonPath('data.recent_audit_logs.0.target', 'Dashboard audit target')
        ->assertJsonMissingPath('data.recent_audit_logs.0.user.email')
        ->assertJsonPath('data.security_status', null);

    $this->getJson('/api/admin/dashboard/export')->assertForbidden();
});

test('only super admins can export the system dashboard report', function () {
    $agency = superAdminDashboardAgency('dashboard-export-agency');
    $agencyAdmin = superAdminDashboardUser('agency_admin', $agency);
    $superAdmin = superAdminDashboardUser('super_admin');
    $research = superAdminDashboardResearch($agency, $agencyAdmin, 'published');

    AuditLog::create([
        'user_id' => $agencyAdmin->id,
        'agency_id' => $agency->id,
        'event' => 'research.published',
        'auditable_type' => Research::class,
        'auditable_id' => $research->id,
        'metadata' => ['target' => $research->title],
        'created_at' => now(),
    ]);

    $this->getJson('/api/admin/dashboard/export')->assertUnauthorized();

    $this->actingAs($agencyAdmin)
        ->get('/api/admin/dashboard/export')
        ->assertForbidden();

    $response = $this->actingAs($superAdmin)
        ->get('/api/admin/dashboard/export')
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf')
        ->assertDownload('rikms-system-report-'.now()->format('Y-m-d').'.pdf');

    expect($response->getContent())->toStartWith('%PDF-');

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $superAdmin->id,
        'event' => 'report.exported',
    ]);
});

test('delegated system activity access separates audit and notification permissions', function () {
    $delegate = superAdminDashboardUser('activity_reviewer');
    $role = superAdminDashboardRole('activity_reviewer');
    $audit = Permission::firstOrCreate(['slug' => 'audit_logs.view'], ['name' => 'Audit logs view', 'module' => 'audit_logs']);
    $notifications = Permission::firstOrCreate(['slug' => 'notifications.view'], ['name' => 'Notifications view', 'module' => 'notifications']);
    $role->permissions()->sync([$audit->id]);

    $this->actingAs($delegate)->getJson('/api/admin/system-activity/logs')->assertOk();
    $this->getJson('/api/admin/system-activity/notifications')->assertForbidden();
    $this->postJson('/api/admin/system-activity/notifications/clear', ['scope' => 'read'])->assertForbidden();
    $this->getJson('/api/admin/system-activity/export?include_notifications=true')->assertForbidden();
    $this->getJson('/api/admin/system-activity/export?include_security_events=true')->assertForbidden();

    $role->permissions()->sync([$audit->id, $notifications->id]);

    $this->actingAs($delegate->fresh())->getJson('/api/admin/system-activity/notifications')->assertOk();
    $this->postJson('/api/admin/notifications/read-all')->assertOk();
    $this->postJson('/api/admin/system-activity/notifications/clear', ['scope' => 'read'])->assertOk();
    $this->getJson('/api/admin/system-activity/logs')->assertOk();
});

test('super admin dashboard api returns database metrics and safe recent records', function () {
    $activeAgency = superAdminDashboardAgency('active-dashboard-agency');
    $inactiveAgency = superAdminDashboardAgency('inactive-dashboard-agency', 'inactive');
    $agencyAdmin = superAdminDashboardUser('agency_admin', $activeAgency);
    $superAdmin = superAdminDashboardUser('super_admin');
    $nonAdminUser = superAdminDashboardUser('unprivileged_user');
    $nonAdminUser->forceFill(['two_factor_confirmed_at' => now()])->save();
    $delegate = superAdminDashboardUser('dashboard_delegate');
    $dashboard = Permission::firstOrCreate(['slug' => 'dashboard.view'], ['name' => 'Dashboard view', 'module' => 'dashboard']);
    superAdminDashboardRole('dashboard_delegate')->permissions()->syncWithoutDetaching([$dashboard->id]);
    $delegate->forceFill([
        'two_factor_secret' => encrypt('test-delegate-secret'),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $agencyAdmin->forceFill(['two_factor_confirmed_at' => now()])->save();

    $draft = superAdminDashboardResearch($activeAgency, $agencyAdmin, 'draft');
    $submitted = superAdminDashboardResearch($activeAgency, $agencyAdmin, 'submitted');
    superAdminDashboardResearch($inactiveAgency, $agencyAdmin, 'under_review');
    superAdminDashboardResearch($activeAgency, $agencyAdmin, 'approved');
    superAdminDashboardResearch($activeAgency, $agencyAdmin, 'published');
    superAdminDashboardResearch($inactiveAgency, $agencyAdmin, 'archived');

    ResearchApproval::create(['research_id' => $submitted->id, 'reviewed_by' => $superAdmin->id, 'status' => 'pending']);

    AccessRequest::create([
        'research_id' => $draft->id,
        'agency_id' => $activeAgency->id,
        'requester_name' => 'Policy Researcher',
        'requester_email' => 'policy@example.test',
        'purpose' => 'Policy review',
        'status' => 'pending',
    ]);

    AccessRequest::create([
        'research_id' => $draft->id,
        'agency_id' => $activeAgency->id,
        'requester_name' => 'Approved Researcher',
        'requester_email' => 'approved@example.test',
        'purpose' => 'Approved request',
        'status' => 'approved',
    ]);

    AccessRequest::create([
        'research_id' => $draft->id,
        'agency_id' => $activeAgency->id,
        'requester_name' => 'Denied Researcher',
        'requester_email' => 'denied@example.test',
        'purpose' => 'Denied request',
        'status' => 'denied',
    ]);

    ResearchFile::create([
        'research_id' => $draft->id,
        'agency_id' => $activeAgency->id,
        'uploaded_by' => $agencyAdmin->id,
        'original_name' => 'dashboard.pdf',
        'stored_name' => 'dashboard.pdf',
        'disk' => 'local',
        'path' => 'research/dashboard.pdf',
        'status' => 'active',
        'uploaded_at' => '2025-01-01 12:00:00',
    ]);

    Notification::create([
        'user_id' => $superAdmin->id,
        'type' => 'dashboard.notice',
        'title' => 'Dashboard notice',
        'message' => 'Unread dashboard notification.',
        'status' => 'unread',
    ]);

    Notification::create([
        'user_id' => $agencyAdmin->id,
        'type' => 'dashboard.other-user-notice',
        'title' => 'Other user dashboard notice',
        'message' => 'This notification must not appear in the super admin count.',
        'status' => 'unread',
    ]);

    AuditLog::create([
        'user_id' => $agencyAdmin->id,
        'agency_id' => $activeAgency->id,
        'event' => 'research.created',
        'auditable_type' => Research::class,
        'auditable_id' => $draft->id,
        'metadata' => ['target' => $draft->title],
        'created_at' => now(),
    ]);

    SecurityEvent::create([
        'user_id' => $agencyAdmin->id,
        'agency_id' => $activeAgency->id,
        'event_type' => 'login.failed',
        'severity' => 'medium',
        'created_at' => now(),
    ]);

    SecurityEvent::create([
        'user_id' => $agencyAdmin->id,
        'agency_id' => $activeAgency->id,
        'event_type' => 'login.failed',
        'severity' => 'medium',
        'created_at' => now()->subDays(2),
    ]);

    SecurityEvent::create([
        'user_id' => $agencyAdmin->id,
        'agency_id' => $activeAgency->id,
        'event_type' => 'account.locked',
        'severity' => 'high',
        'created_at' => now(),
    ]);

    SecurityEvent::create([
        'user_id' => $agencyAdmin->id,
        'agency_id' => $activeAgency->id,
        'event_type' => 'account.locked',
        'severity' => 'high',
        'created_at' => now(),
    ]);

    $response = $this->actingAs($superAdmin)
        ->getJson('/api/admin/dashboard')
        ->assertOk()
        ->assertJsonStructure([
            'message',
            'data' => [
                'metrics',
                'recent_audit_logs',
                'pending_moderation_items',
                'research_by_agency',
                'research_uploads_by_year',
                'security_status',
            ],
            'meta',
        ])
        ->assertJsonPath('message', 'Admin dashboard loaded successfully.')
        ->assertJsonPath('data.metrics.total_agencies', 2)
        ->assertJsonPath('data.metrics.active_agencies', 1)
        ->assertJsonPath('data.metrics.inactive_agencies', 1)
        ->assertJsonPath('data.metrics.total_users', 4)
        ->assertJsonPath('data.metrics.agency_admin_users', 1)
        ->assertJsonPath('data.metrics.super_admin_users', 1)
        ->assertJsonPath('data.metrics.total_research', 6)
        ->assertJsonPath('data.metrics.draft_research', 1)
        ->assertJsonPath('data.metrics.submitted_research', 1)
        ->assertJsonPath('data.metrics.under_review_research', 1)
        ->assertJsonPath('data.metrics.approved_research', 1)
        ->assertJsonPath('data.metrics.published_research', 1)
        ->assertJsonPath('data.metrics.archived_research', 1)
        ->assertJsonPath('data.metrics.total_access_requests', 3)
        ->assertJsonPath('data.metrics.pending_access_requests', 1)
        ->assertJsonPath('data.metrics.approved_access_requests', 1)
        ->assertJsonPath('data.metrics.denied_access_requests', 1)
        ->assertJsonPath('data.metrics.pending_moderation_count', 2)
        ->assertJsonPath('data.metrics.pending_research_approvals', 1)
        ->assertJsonCount(2, 'data.pending_moderation_items')
        ->assertJsonPath('data.metrics.total_uploads', 1)
        ->assertJsonPath('data.research_uploads_by_year', [['year' => 2025, 'count' => 1]])
        ->assertJsonPath('data.metrics.unread_notifications_count', 1)
        ->assertJsonPath('data.metrics.unresolved_security_events', 4)
        ->assertJsonPath('data.security_status.mfa_enabled_accounts', 2)
        ->assertJsonPath('data.security_status.mfa_eligible_accounts', 3)
        ->assertJsonPath('data.security_status.recent_failed_logins', 1)
        ->assertJsonPath('data.security_status.locked_accounts', 1);

    $payload = $response->json('data');

    expect($payload['recent_audit_logs'])->not->toBeEmpty()
        ->and($payload['recent_audit_logs'][0]['user'])->not->toHaveKeys([
            'password',
            'remember_token',
            'two_factor_secret',
            'two_factor_recovery_codes',
        ]);
});
