<?php

use App\Jobs\ParsePdfDocumentJob;
use App\Models\Agency;
use App\Models\ArchiveRecord;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\Permission;
use App\Models\PlatformSetting;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\Role;
use App\Models\User;
use App\Services\PlatformSettingsService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Smalot\PdfParser\Parser;

function enablePhase5AiProcessing(): void
{
    $service = app(PlatformSettingsService::class);
    $definition = $service->definition(PlatformSettingsService::AI_PROCESSING_ENABLED);

    PlatformSetting::updateOrCreate(
        ['key' => PlatformSettingsService::AI_PROCESSING_ENABLED],
        [
            'value' => 'true',
            'type' => 'boolean',
            'group' => $definition['group'] ?? 'ai',
            'label' => $definition['label'] ?? 'AI Processing Enabled',
            'is_public' => false,
            'is_encrypted' => false,
        ],
    );

    $service->forgetCache();
}

function createPhase5Agency(string $slug): Agency
{
    return Agency::create([
        'slug' => $slug,
        'name' => str($slug)->replace('-', ' ')->title()->toString(),
        'short_name' => str($slug)->upper()->toString(),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

function createPhase5Role(string $slug): Role
{
    $role = Role::updateOrCreate(
        ['slug' => $slug],
        [
            'name' => str($slug)->replace('_', ' ')->title()->toString(),
            'display_name' => str($slug)->replace('_', ' ')->title()->toString(),
            'is_system' => true,
            'is_active' => true,
        ],
    );

    if ($slug === 'agency_admin') {
        foreach (['archive.manage', 'archive.restore'] as $permissionSlug) {
            $permission = Permission::updateOrCreate(
                ['slug' => $permissionSlug],
                ['name' => $permissionSlug, 'module' => 'archive'],
            );
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }
    }

    return $role;
}

function createPhase5User(string $role, ?Agency $agency = null): User
{
    $user = User::factory()->create([
        'agency_id' => $agency?->id,
        'role' => $role,
        'status' => 'active',
    ]);

    $user->roles()->syncWithoutDetaching([
        createPhase5Role($role)->id => ['assigned_at' => now()],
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

function createPhase5Research(Agency $agency, User $uploader, string $status = 'draft'): Research
{
    return Research::create([
        'slug' => 'phase-5-'.str()->random(8),
        'agency_id' => $agency->id,
        'uploaded_by' => $uploader->id,
        'title' => 'Phase 5 Research',
        'abstract' => 'A Phase 5 integration record.',
        'authors' => ['RIKMS Tester'],
        'publication_year' => 2026,
        'category' => 'Governance',
        'sdgs' => ['SDG 16'],
        'keywords' => ['phase 5'],
        'status' => $status,
        'access_level' => 'request_required',
    ]);
}

function createPhase5ResearchFile(Research $research, Agency $agency, User $uploader, array $metadata): ResearchFile
{
    return ResearchFile::create([
        'research_id' => $research->id,
        'agency_id' => $agency->id,
        'uploaded_by' => $uploader->id,
        'original_name' => 'phase5.pdf',
        'stored_name' => 'phase5.pdf',
        'disk' => 'local',
        'path' => 'research/'.$research->id.'/phase5.pdf',
        'mime_type' => 'application/pdf',
        'extension' => 'pdf',
        'size_bytes' => 1024,
        'checksum' => hash('sha256', 'phase5'),
        'file_type' => 'research_document',
        'visibility' => 'private',
        'access_level' => 'restricted',
        'status' => 'active',
        'metadata' => $metadata,
        'uploaded_at' => now(),
    ]);
}

test('agency and admin AI result endpoints enforce scope and return graceful empty states', function () {
    $ownAgency = createPhase5Agency('phase-five-ai-own');
    $otherAgency = createPhase5Agency('phase-five-ai-other');
    $agencyAdmin = createPhase5User('agency_admin', $ownAgency);
    $otherAdmin = createPhase5User('agency_admin', $otherAgency);
    $superAdmin = createPhase5User('super_admin');
    $ownResearch = createPhase5Research($ownAgency, $agencyAdmin, 'submitted');
    $otherResearch = createPhase5Research($otherAgency, $otherAdmin, 'submitted');

    $this->actingAs($agencyAdmin)
        ->getJson("/api/agency/research/{$ownResearch->id}/ai-results")
        ->assertOk()
        ->assertJsonPath('data.research_id', $ownResearch->id)
        ->assertJsonPath('data.ai_metadata.status', 'not_available')
        ->assertJsonPath('data.pdf_parsing_result.status', 'not_available')
        ->assertJsonPath('data.sdg_classification.status', 'not_available')
        ->assertJsonMissingPath('data.ai_metadata.raw_payload');

    $this->actingAs($agencyAdmin)
        ->getJson("/api/agency/research/{$otherResearch->id}/ai-results")
        ->assertForbidden();

    $this->actingAs($superAdmin)
        ->getJson("/api/admin/research/{$otherResearch->id}/ai-results")
        ->assertOk()
        ->assertJsonPath('data.research_id', $otherResearch->id);
});

test('agency AI results expose queued relational pipeline status before mongo results exist', function () {
    $agency = createPhase5Agency('phase-five-ai-queued');
    $agencyAdmin = createPhase5User('agency_admin', $agency);
    $research = createPhase5Research($agency, $agencyAdmin, 'submitted');

    createPhase5ResearchFile($research, $agency, $agencyAdmin, [
        'ai_processing' => 'queued',
    ]);

    $this->actingAs($agencyAdmin)
        ->getJson("/api/agency/research/{$research->id}/ai-results")
        ->assertOk()
        ->assertJsonPath('data.pdf_parsing_result.status', 'queued')
        ->assertJsonPath('data.ai_metadata.status', 'queued')
        ->assertJsonPath('data.sdg_classification.status', 'queued')
        ->assertJsonPath('data.ai_metadata.message', 'AI metadata extraction is queued.');
});

test('agency AI results expose skipped relational pipeline status when mongodb is unavailable', function () {
    $agency = createPhase5Agency('phase-five-ai-skipped');
    $agencyAdmin = createPhase5User('agency_admin', $agency);
    $research = createPhase5Research($agency, $agencyAdmin, 'submitted');

    createPhase5ResearchFile($research, $agency, $agencyAdmin, [
        'ai_processing' => [
            'pdf_parsing' => [
                'status' => 'skipped',
                'message' => 'MONGODB_URI is not configured.',
            ],
            'ai_metadata' => [
                'status' => 'skipped',
                'message' => 'MONGODB_URI is not configured.',
            ],
            'sdg_classification' => [
                'status' => 'skipped',
                'message' => 'MONGODB_URI is not configured.',
            ],
        ],
    ]);

    $this->actingAs($agencyAdmin)
        ->getJson("/api/agency/research/{$research->id}/ai-results")
        ->assertOk()
        ->assertJsonPath('data.pdf_parsing_result.status', 'skipped')
        ->assertJsonPath('data.ai_metadata.status', 'skipped')
        ->assertJsonPath('data.sdg_classification.status', 'skipped')
        ->assertJsonPath('data.ai_metadata.message', 'MONGODB_URI is not configured.');
});

test('agency AI results expose failed relational pipeline status with processing error message', function () {
    $agency = createPhase5Agency('phase-five-ai-failed');
    $agencyAdmin = createPhase5User('agency_admin', $agency);
    $research = createPhase5Research($agency, $agencyAdmin, 'submitted');
    $message = 'No extracted PDF text is available for metadata extraction.';

    createPhase5ResearchFile($research, $agency, $agencyAdmin, [
        'ai_processing' => [
            'pdf_parsing' => [
                'status' => 'completed',
            ],
            'ai_metadata' => [
                'status' => 'failed',
                'message' => $message,
            ],
        ],
    ]);

    $this->actingAs($agencyAdmin)
        ->getJson("/api/agency/research/{$research->id}/ai-results")
        ->assertOk()
        ->assertJsonPath('data.pdf_parsing_result.status', 'completed')
        ->assertJsonPath('data.ai_metadata.status', 'failed')
        ->assertJsonPath('data.ai_metadata.message', $message)
        ->assertJsonPath('data.ai_metadata.processing_errors.0', $message)
        ->assertJsonPath('data.sdg_classification.status', 'queued');
});

test('agency AI process endpoint rejects research records without uploaded files', function () {
    config(['queue.default' => 'database']);
    enablePhase5AiProcessing();

    $agency = createPhase5Agency('phase-five-ai-process-no-file');
    $agencyAdmin = createPhase5User('agency_admin', $agency);
    $research = createPhase5Research($agency, $agencyAdmin, 'draft');

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/research/{$research->id}/ai-results/process")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'No active authoritative main PDF is available for this research version.')
        ->assertJsonPath('errors.code.0', 'MAIN_PDF_NOT_FOUND');
});

test('agency AI process endpoint enforces agency scope', function () {
    config(['queue.default' => 'database']);
    $ownAgency = createPhase5Agency('phase-five-ai-process-own');
    $otherAgency = createPhase5Agency('phase-five-ai-process-other');
    $agencyAdmin = createPhase5User('agency_admin', $ownAgency);
    $otherAdmin = createPhase5User('agency_admin', $otherAgency);
    $otherResearch = createPhase5Research($otherAgency, $otherAdmin, 'submitted');

    createPhase5ResearchFile($otherResearch, $otherAgency, $otherAdmin, [
        'ai_processing' => 'queued',
    ]);

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/research/{$otherResearch->id}/ai-results/process")
        ->assertForbidden();
});

test('agency AI process endpoint queues the authoritative latest file without calling mongodb inline', function () {
    config(['queue.default' => 'database']);
    Queue::fake();
    config(['database.connections.mongodb.dsn' => null]);
    enablePhase5AiProcessing();

    $agency = createPhase5Agency('phase-five-ai-process-skipped');
    $agencyAdmin = createPhase5User('agency_admin', $agency);
    $research = createPhase5Research($agency, $agencyAdmin, 'draft');
    $olderFile = createPhase5ResearchFile($research, $agency, $agencyAdmin, [
        'ai_processing' => 'queued',
    ]);
    $olderFile->forceFill([
        'uploaded_at' => now()->subMinutes(5),
        'status' => 'archived',
        'archived_at' => now()->subMinute(),
    ])->save();
    $latestFile = createPhase5ResearchFile($research, $agency, $agencyAdmin, [
        'ai_processing' => 'queued',
    ]);

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/research/{$research->id}/ai-results/process")
        ->assertAccepted()
        ->assertJsonPath('data.file_id', $latestFile->id)
        ->assertJsonPath('data.status', 'queued');

    Queue::assertPushed(ParsePdfDocumentJob::class, 1);
    expect($latestFile->refresh()->metadata['ai_processing']['run']['status'])->toBe('queued')
        ->and($olderFile->refresh()->metadata['ai_processing'])->toBe('queued');
});

test('agency admin can archive list and restore own non published research only', function () {
    $agency = createPhase5Agency('phase-five-archive-agency');
    $otherAgency = createPhase5Agency('phase-five-archive-other');
    $agencyAdmin = createPhase5User('agency_admin', $agency);
    $otherAdmin = createPhase5User('agency_admin', $otherAgency);
    $research = createPhase5Research($agency, $agencyAdmin, 'draft');
    $publishedResearch = createPhase5Research($agency, $agencyAdmin, 'published');
    $otherResearch = createPhase5Research($otherAgency, $otherAdmin, 'draft');

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/research/{$publishedResearch->id}/archive", [
            'reason' => 'Agency tried to archive published record.',
        ])
        ->assertForbidden();

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/research/{$otherResearch->id}/archive", [
            'reason' => 'Cross agency archive attempt.',
        ])
        ->assertForbidden();

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/research/{$research->id}/archive", [
            'reason' => 'Superseded draft.',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'archived');

    $this->actingAs($agencyAdmin)
        ->getJson('/api/agency/archive/research')
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 1);

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/research/{$research->id}/restore")
        ->assertOk()
        ->assertJsonPath('data.status', 'draft');

    $this->assertDatabaseHas('audit_logs', ['event' => 'agency.research.archived']);
    $this->assertDatabaseHas('audit_logs', ['event' => 'agency.research.restored']);
});

test('agency admin can delete own archived research from archive', function () {
    $agency = createPhase5Agency('phase-five-archive-delete-agency');
    $otherAgency = createPhase5Agency('phase-five-archive-delete-other');
    $agencyAdmin = createPhase5User('agency_admin', $agency);
    $otherAdmin = createPhase5User('agency_admin', $otherAgency);
    $research = createPhase5Research($agency, $agencyAdmin, 'draft');
    $otherResearch = createPhase5Research($otherAgency, $otherAdmin, 'draft');
    $activeResearch = createPhase5Research($agency, $agencyAdmin, 'submitted');

    $this->actingAs($agencyAdmin)
        ->deleteJson("/api/agency/research/{$activeResearch->id}/archive")
        ->assertForbidden();

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/research/{$research->id}/archive", [
            'reason' => 'No longer needed in agency archive.',
        ])
        ->assertOk();

    $this->actingAs($otherAdmin)
        ->postJson("/api/agency/research/{$otherResearch->id}/archive", [
            'reason' => 'Other agency archive.',
        ])
        ->assertOk();

    $this->actingAs($agencyAdmin)
        ->deleteJson("/api/agency/research/{$otherResearch->id}/archive")
        ->assertForbidden();

    $this->actingAs($agencyAdmin)
        ->deleteJson("/api/agency/research/{$research->id}/archive")
        ->assertOk()
        ->assertJsonPath('data.id', $research->id);

    $this->assertSoftDeleted('research', ['id' => $research->id]);

    $this->actingAs($agencyAdmin)
        ->getJson('/api/agency/archive/research')
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 0);

    $this->assertDatabaseHas('audit_logs', ['event' => 'agency.research.deleted']);
});

test('admin can list archived research and restore records', function () {
    $agency = createPhase5Agency('phase-five-admin-archive');
    $agencyAdmin = createPhase5User('agency_admin', $agency);
    $superAdmin = createPhase5User('super_admin');
    $research = createPhase5Research($agency, $agencyAdmin, 'archived');

    $research->update([
        'archived_at' => now(),
        'archived_by' => $superAdmin->id,
        'archive_reason' => 'Admin archive listing test.',
    ]);

    ArchiveRecord::create([
        'archivable_type' => $research->getMorphClass(),
        'archivable_id' => $research->id,
        'archived_by' => $superAdmin->id,
        'reason' => 'Admin archive listing test.',
        'metadata' => ['previous_status' => 'published'],
        'archived_at' => now(),
    ]);

    $this->actingAs($superAdmin)
        ->getJson('/api/admin/archive/research')
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.archive_reason', 'Admin archive listing test.');

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/research/{$research->id}/restore")
        ->assertOk()
        ->assertJsonPath('data.status', 'published');
});

test('admin research restore requires an active owning agency', function (string $agencyState) {
    $agency = createPhase5Agency('phase-five-restore-owner');
    $uploader = createPhase5User('agency_admin', $agency);
    $superAdmin = createPhase5User('super_admin');
    $research = createPhase5Research($agency, $uploader, 'archived');
    $research->update(['archived_at' => now(), 'archived_by' => $superAdmin->id]);

    $agency->update(['status' => 'inactive', 'archived_at' => $agencyState === 'archived' ? now() : null]);
    if ($agencyState === 'deleted') {
        $agency->delete();
    }

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/research/{$research->id}/restore")
        ->assertConflict()
        ->assertJsonPath('message', 'Restore or activate the owning agency before restoring this research.');

    expect($research->fresh()->status)->toBe('archived');
    $this->assertDatabaseMissing('audit_logs', ['event' => 'research.restored']);
})->with(['inactive', 'archived', 'deleted']);

test('admin archive exports honor date ranges and include recoverable soft-deleted files', function () {
    $this->travelTo(now()->setDate(2027, 2, 15)->endOfDay());
    $agency = createPhase5Agency('phase-five-export-owner');
    $uploader = createPhase5User('agency_admin', $agency);
    $superAdmin = createPhase5User('super_admin');
    $recent = createPhase5Research($agency, $uploader, 'archived');
    $recent->update(['title' => 'Within the export range', 'archived_at' => '2027-02-15 23:59:59']);
    $older = createPhase5Research($agency, $uploader, 'archived');
    $older->update(['title' => 'Outside the export range', 'archived_at' => '2026-12-20 10:00:00']);
    $file = createPhase5ResearchFile($recent, $agency, $uploader, []);
    $file->update(['status' => 'archived', 'archived_at' => '2027-02-14 00:00:00']);
    $file->delete();

    $this->actingAs($superAdmin);
    $content = $this->get('/api/admin/archive/export?date_range=custom&start_date=2027-02-14&end_date=2027-02-15')
        ->assertOk()->streamedContent();
    expect($content)->toContain($recent->title, $file->original_name)->not->toContain($older->title);

    $content = $this->get('/api/admin/archive/export?date_range=last-7-days')
        ->assertOk()->streamedContent();
    expect($content)->toContain($recent->title, $file->original_name)->not->toContain($older->title);

    $this->getJson('/api/admin/archive/export?date_range=custom&start_date=2027-02-15&end_date=2027-02-14')
        ->assertUnprocessable()->assertJsonValidationErrors('end_date');
    $this->getJson('/api/admin/archive/research?date=this-year')
        ->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $recent->id);
});

test('admin can download a PDF archive report with the selected dates and sections', function () {
    $this->travelTo(now()->setDate(2027, 2, 15)->setTime(12, 0));
    $agency = createPhase5Agency('phase-five-pdf-export');
    $superAdmin = createPhase5User('super_admin');
    $uploader = createPhase5User('agency_admin', $agency);
    $included = createPhase5Research($agency, $uploader, 'archived');
    $included->update(['title' => 'Research within range', 'archived_at' => now()]);
    $excluded = createPhase5Research($agency, $uploader, 'archived');
    $excluded->update(['title' => 'Research outside range', 'archived_at' => now()->subMonth()]);
    $file = createPhase5ResearchFile($included, $agency, $uploader, []);
    $file->update(['status' => 'archived', 'archived_at' => now()]);

    $this->actingAs($superAdmin);
    $report = $this->get('/api/admin/archive/export?format=pdf&date_range=custom&start_date=2027-02-15&end_date=2027-02-15&include_files=false')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertDownload('admin-archive-report-20270215-120000.pdf');

    $content = $report->getContent();
    expect($content)->toStartWith('%PDF-');
    $reportText = (new Parser)->parseContent($content)->getText();
    expect($reportText)->toContain('Archive Report', $included->title)
        ->not->toContain($excluded->title)
        ->not->toContain($file->original_name);

    $this->getJson('/api/admin/archive/export?format=excel')
        ->assertUnprocessable()->assertJsonValidationErrors('format');
});

test('admin archive activity recognizes lifecycle events and counts restores within seven days', function () {
    $this->freezeTime();
    $superAdmin = createPhase5User('super_admin');
    $entries = [
        ['research.restored', Research::class, now()->subDays(2)],
        ['research.restored', Research::class, now()->subDays(8)],
        ['research.restored', Role::class, now()],
        ['agency.logo_removed', Agency::class, now()],
        ['agency_admin_user.removed', User::class, now()],
        ['admin.user.deleted', User::class, now()],
    ];

    foreach ($entries as [$event, $model, $createdAt]) {
        AuditLog::create([
            'event' => $event,
            'auditable_type' => (new $model)->getMorphClass(),
            'auditable_id' => 1,
            'created_at' => $createdAt,
        ]);
    }

    $this->actingAs($superAdmin)->getJson('/api/admin/archive/activity')
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 4)
        ->assertJsonPath('meta.recently_restored', 1)
        ->assertJsonPath('data.0.type', 'record-permanently-deleted')
        ->assertJsonPath('data.1.type', 'user-archived');
});

test('admin can delete archived research from archive', function () {
    $agency = createPhase5Agency('phase-five-admin-archive-delete');
    $agencyAdmin = createPhase5User('agency_admin', $agency);
    $superAdmin = createPhase5User('super_admin');
    $research = createPhase5Research($agency, $agencyAdmin, 'archived');
    $activeResearch = createPhase5Research($agency, $agencyAdmin, 'published');

    $research->update([
        'archived_at' => now(),
        'archived_by' => $superAdmin->id,
        'archive_reason' => 'Admin archive delete test.',
    ]);

    ArchiveRecord::create([
        'archivable_type' => $research->getMorphClass(),
        'archivable_id' => $research->id,
        'archived_by' => $superAdmin->id,
        'reason' => 'Admin archive delete test.',
        'metadata' => ['previous_status' => 'published'],
        'archived_at' => now(),
    ]);

    $this->actingAs($superAdmin)
        ->deleteJson("/api/admin/research/{$activeResearch->id}/archive")
        ->assertUnprocessable();

    $this->actingAs($superAdmin)
        ->deleteJson("/api/admin/research/{$research->id}/archive")
        ->assertOk()
        ->assertJsonPath('data.id', $research->id);

    $this->assertSoftDeleted('research', ['id' => $research->id]);

    $this->actingAs($superAdmin)
        ->getJson('/api/admin/archive/research')
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 0);

    $this->assertDatabaseHas('audit_logs', ['event' => 'admin.research.deleted']);
});

test('admin can list archived agencies users and files and export them', function () {
    $agency = createPhase5Agency('phase-five-admin-archive-connected');
    $archivedAgency = createPhase5Agency('phase-five-admin-archive-agency-list');
    $agencyAdmin = createPhase5User('agency_admin', $agency);
    $archivedUser = createPhase5User('agency_admin', $agency);
    $superAdmin = createPhase5User('super_admin');
    $research = createPhase5Research($agency, $agencyAdmin, 'published');
    $file = createPhase5ResearchFile($research, $agency, $agencyAdmin, []);

    $archivedAgency->forceFill([
        'status' => 'archived',
        'archived_at' => now()->subDays(2),
        'archived_by' => $superAdmin->id,
        'archive_reason' => 'Agency archive list test.',
    ])->save();

    $archivedUser->forceFill([
        'status' => 'inactive',
        'archived_at' => now()->subDay(),
        'archived_by' => $superAdmin->id,
        'archive_reason' => 'User archive list test.',
    ])->save();

    $file->forceFill([
        'status' => 'archived',
        'archived_at' => now(),
        'archived_by' => $superAdmin->id,
        'archive_reason' => 'File archive list test.',
    ])->save();

    $this->actingAs($superAdmin)
        ->getJson('/api/admin/archive/agencies')
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.archive_reason', 'Agency archive list test.');

    $this->actingAs($superAdmin)
        ->getJson('/api/admin/archive/users')
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.archive_reason', 'User archive list test.');

    $this->actingAs($superAdmin)
        ->getJson('/api/admin/archive/files')
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.archive_reason', 'File archive list test.');

    $content = $this->actingAs($superAdmin)
        ->get('/api/admin/archive/export?include_research=false&include_files=true&include_agencies=true&include_users=true')
        ->assertOk()
        ->streamedContent();

    expect($content)
        ->toContain('File')
        ->toContain('phase5.pdf')
        ->toContain('Agency')
        ->toContain($archivedAgency->name)
        ->toContain('User')
        ->toContain($archivedUser->name);
});

test('admin can restore and delete archived agencies users and files', function () {
    Storage::fake('local');
    $agency = createPhase5Agency('phase-five-admin-archive-actions');
    $agencyAdmin = createPhase5User('agency_admin', $agency);
    $superAdmin = createPhase5User('super_admin');
    $research = createPhase5Research($agency, $agencyAdmin, 'published');
    $file = createPhase5ResearchFile($research, $agency, $agencyAdmin, []);
    $archivedAgency = createPhase5Agency('phase-five-admin-archive-restore-agency');
    $deletedAgency = createPhase5Agency('phase-five-admin-archive-delete-agency');
    $archivedUser = createPhase5User('agency_admin', $agency);
    $deletedUser = createPhase5User('agency_admin', $agency);
    $deletedFile = createPhase5ResearchFile($research, $agency, $agencyAdmin, [
        'variant' => 'delete',
    ]);

    foreach ([$file, $deletedFile] as $archivedFile) {
        Storage::disk('local')->put($archivedFile->path, 'phase 5 PDF');
        $archivedFile->forceFill([
            'status' => 'archived',
            'archived_at' => now(),
            'archived_by' => $superAdmin->id,
            'archive_reason' => 'File archive action test.',
        ])->save();
    }
    $file->delete();

    foreach ([$archivedAgency, $deletedAgency] as $agencyRecord) {
        $agencyRecord->forceFill([
            'status' => 'archived',
            'archived_at' => now(),
            'archived_by' => $superAdmin->id,
            'archive_reason' => 'Agency archive action test.',
        ])->save();
    }

    foreach ([$archivedUser, $deletedUser] as $userRecord) {
        $userRecord->forceFill([
            'agency_id' => null,
            'status' => 'inactive',
            'archived_at' => now(),
            'archived_by' => $superAdmin->id,
            'archive_reason' => 'User archive action test.',
        ])->save();

        AuditLog::create([
            'user_id' => $superAdmin->id,
            'event' => 'agency_admin_user.removed',
            'auditable_type' => $userRecord->getMorphClass(),
            'auditable_id' => $userRecord->id,
            'old_values' => ['agency_id' => $agency->id],
            'new_values' => ['agency_id' => null],
            'created_at' => now(),
        ]);
    }

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/research-files/{$file->id}/restore")
        ->assertOk()
        ->assertJsonPath('data.status', 'active');
    $this->assertNotSoftDeleted('research_files', ['id' => $file->id]);

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/agencies/{$archivedAgency->id}/restore")
        ->assertOk()
        ->assertJsonPath('data.status', 'active');

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/users/{$archivedUser->id}/restore")
        ->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.agency.short_name', $agency->short_name);

    $this->actingAs($superAdmin)
        ->deleteJson("/api/admin/research-files/{$deletedFile->id}/archive")
        ->assertOk();

    $this->actingAs($superAdmin)
        ->deleteJson("/api/admin/agencies/{$deletedAgency->id}/archive")
        ->assertOk();

    $this->actingAs($superAdmin)
        ->deleteJson("/api/admin/users/{$deletedUser->id}/archive")
        ->assertOk();

    $this->assertSoftDeleted('research_files', ['id' => $deletedFile->id]);
    Storage::disk('local')->assertExists($deletedFile->path);
    $this->assertSoftDeleted('agencies', ['id' => $deletedAgency->id]);
    $this->assertSoftDeleted('users', ['id' => $deletedUser->id]);
    $this->assertDatabaseHas('audit_logs', ['event' => 'admin.file.restored']);
    $this->assertDatabaseHas('audit_logs', ['event' => 'admin.agency.restored']);
    $this->assertDatabaseHas('audit_logs', ['event' => 'admin.user.restored']);
});

test('archive recovery preserves the original custom role instead of granting agency admin', function () {
    $superAdmin = createPhase5User('super_admin');
    $recordsOfficer = createPhase5User('records_officer');

    $recordsOfficer->forceFill([
        'status' => 'inactive',
        'archived_at' => now(),
        'archived_by' => $superAdmin->id,
        'archive_reason' => 'Recovery role regression test.',
    ])->save();

    AuditLog::create([
        'user_id' => $superAdmin->id,
        'event' => 'agency_admin_user.removed',
        'auditable_type' => $recordsOfficer->getMorphClass(),
        'auditable_id' => $recordsOfficer->id,
        'old_values' => [
            'role' => 'records_officer',
            'agency_id' => null,
        ],
        'new_values' => ['status' => 'inactive'],
        'created_at' => now(),
    ]);

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/users/{$recordsOfficer->id}/restore")
        ->assertOk()
        ->assertJsonPath('data.role', 'records_officer')
        ->assertJsonPath('data.roles.0', 'records_officer');

    expect($recordsOfficer->fresh()->role)->toBe('records_officer')
        ->and($recordsOfficer->fresh()->roles()->pluck('slug')->all())->toBe(['records_officer']);
});

test('records deleted from the archive cannot be restored through direct endpoints', function () {
    $superAdmin = createPhase5User('super_admin');
    $agency = createPhase5Agency('phase-five-terminal-archive-delete');
    $user = createPhase5User('agency_admin', $agency);

    $agency->forceFill([
        'status' => 'archived',
        'archived_at' => now(),
        'archived_by' => $superAdmin->id,
    ])->save();

    $user->forceFill([
        'status' => 'inactive',
        'archived_at' => now(),
        'archived_by' => $superAdmin->id,
    ])->save();
    $user->delete();

    $this->actingAs($superAdmin)
        ->deleteJson("/api/admin/agencies/{$agency->id}/archive")
        ->assertOk();
    $this->actingAs($superAdmin)
        ->postJson("/api/admin/agencies/{$agency->id}/restore")
        ->assertStatus(410);

    $this->actingAs($superAdmin)
        ->deleteJson("/api/admin/users/{$user->id}/archive")
        ->assertOk();
    $this->actingAs($superAdmin)
        ->postJson("/api/admin/users/{$user->id}/restore")
        ->assertStatus(410);

    $this->actingAs($superAdmin)
        ->getJson('/api/admin/archive/users')
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 0);

    expect($user->fresh()->roles()->exists())->toBeFalse();
});

test('notification mark read endpoints only update notifications in scope', function () {
    $agency = createPhase5Agency('phase-five-notifications');
    $agencyAdmin = createPhase5User('agency_admin', $agency);
    $otherUser = createPhase5User('other_agency_user');
    $superAdmin = createPhase5User('super_admin');
    $ownNotification = Notification::create([
        'user_id' => $agencyAdmin->id,
        'type' => 'research.submitted',
        'title' => 'Own notification',
        'message' => 'A notification for the agency admin.',
        'status' => 'unread',
    ]);
    $agencyNotification = Notification::create([
        'agency_id' => $agency->id,
        'type' => 'research.archived',
        'title' => 'Agency notification',
        'message' => 'A notification for the agency.',
        'status' => 'unread',
    ]);
    $otherNotification = Notification::create([
        'user_id' => $otherUser->id,
        'type' => 'private',
        'title' => 'Other notification',
        'message' => 'A notification for another user.',
        'status' => 'unread',
    ]);
    $systemNotification = Notification::create([
        'type' => 'system',
        'title' => 'System notification',
        'message' => 'A notification for admins.',
        'status' => 'unread',
    ]);

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/notifications/{$ownNotification->id}/read")
        ->assertOk()
        ->assertJsonPath('data.notification.status', 'read');

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/notifications/{$otherNotification->id}/read")
        ->assertForbidden();

    $this->actingAs($agencyAdmin)
        ->postJson('/api/agency/notifications/read-all')
        ->assertOk()
        ->assertJsonPath('data.unread_count', 0);

    $this->assertDatabaseHas('notification_user_states', [
        'notification_id' => $agencyNotification->id,
        'user_id' => $agencyAdmin->id,
    ]);
    $this->assertDatabaseHas('notifications', [
        'id' => $agencyNotification->id,
        'status' => 'unread',
    ]);

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/notifications/{$ownNotification->id}/unread")
        ->assertOk()
        ->assertJsonPath('data.notification.status', 'unread')
        ->assertJsonPath('data.notification.read_at', null)
        ->assertJsonPath('data.unread_count', 1);

    $this->assertDatabaseHas('notifications', [
        'id' => $ownNotification->id,
        'status' => 'unread',
        'read_at' => null,
    ]);

    $this->actingAs($agencyAdmin)
        ->postJson("/api/agency/notifications/{$otherNotification->id}/unread")
        ->assertForbidden();

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/notifications/{$systemNotification->id}/read")
        ->assertOk()
        ->assertJsonPath('data.notification.status', 'read');
});
