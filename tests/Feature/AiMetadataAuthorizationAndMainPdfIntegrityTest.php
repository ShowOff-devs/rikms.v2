<?php

use App\Models\Agency;
use App\Models\Mongo\AiMetadata;
use App\Models\Mongo\PdfParsingResult;
use App\Models\Mongo\SdgClassification;
use App\Models\PlatformSetting;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\ResearchReportHighlight;
use App\Models\Role;
use App\Models\User;
use App\Services\AiPipelineResultWriter;
use App\Services\AiPipelineRunManager;
use App\Services\PlatformSettingsService;
use App\Services\Reports\PARAiMetadataAvailability;
use App\Services\RequiredAuditWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    if (! in_array('agency-ai-mongodb', $this->groups(), true)) {
        return;
    }

    $uri = env('RIKMS_AI_TEST_MONGODB_URI');
    if (! filled($uri)) {
        $this->markTestSkipped('Requires a disposable MongoDB service via RIKMS_AI_TEST_MONGODB_URI.');
    }

    // Provision a fresh namespace per case. Never use the application MongoDB settings.
    $database = 'rikms_agency_ai_test_'.bin2hex(random_bytes(12));
    config([
        'database.connections.mongodb.dsn' => $uri,
        'database.connections.mongodb.database' => $database,
    ]);
    DB::purge('mongodb');
    DB::connection('mongodb')->getDatabase($database)->command(['ping' => 1])->toArray();
    config(['testing.agency_ai_mongo_database' => $database]);
});

afterEach(function () {
    $database = config('testing.agency_ai_mongo_database');
    if (is_string($database) && preg_match('/\Arikms_agency_ai_test_[a-f0-9]{24}\z/', $database)
        && $database === config('database.connections.mongodb.database')) {
        DB::connection('mongodb')->getDatabase($database)->drop();
        DB::purge('mongodb');
    }
});

test('storage repair retains orphaned documents in every AI result collection', function () {
    Storage::fake('local');
    config(['rikms.uploads.reconciliation_repair_enabled' => true]);

    $models = [PdfParsingResult::class, AiMetadata::class, SdgClassification::class];

    foreach ($models as $model) {
        $model::create([
            'file_id' => 8001,
            'research_id' => 8002,
            'agency_id' => 8003,
            'processing_status' => 'completed',
        ]);
    }

    $this->artisan('rikms:storage-reconcile --repair')->assertFailed();

    foreach ($models as $model) {
        expect($model::query()->where('file_id', 8001)->count())->toBe(1);
    }
})->group('agency-ai-mongodb');

function aiSecurityAgency(string $suffix): Agency
{
    return Agency::create([
        'slug' => 'ai-security-'.$suffix,
        'name' => 'AI Security '.str($suffix)->headline(),
        'short_name' => str($suffix)->upper()->limit(12, '')->toString(),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

function aiSecurityUser(Agency $agency, string $email): User
{
    $role = Role::updateOrCreate(
        ['slug' => 'agency_admin'],
        ['name' => 'Agency Admin', 'display_name' => 'Agency Admin', 'is_system' => true, 'is_active' => true],
    );
    $user = User::factory()->create([
        'agency_id' => $agency->id,
        'email' => $email,
        'role' => 'agency_admin',
        'status' => 'active',
    ]);
    $user->roles()->syncWithoutDetaching([$role->id => ['assigned_at' => now()]]);

    return $user;
}

function aiSecurityResearch(
    Agency $agency,
    User $user,
    string $suffix,
    string $status = 'draft',
    string $documentType = 'research-study',
): Research {
    return Research::create([
        'slug' => 'ai-security-'.$suffix,
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'title' => 'Original '.$suffix,
        'abstract' => 'Original abstract.',
        'authors' => ['Original Author'],
        'publication_year' => 2026,
        'category' => 'Governance',
        'document_type' => $documentType,
        'status' => $status,
        'access_level' => 'restricted',
        'archived_at' => $status === 'archived' ? now() : null,
    ]);
}

function aiSecurityFile(
    Research $research,
    Agency $agency,
    User $user,
    string $suffix,
    string $fileType = 'research_document',
    string $mime = 'application/pdf',
    ?int $highlightId = null,
): ResearchFile {
    return ResearchFile::create([
        'research_id' => $research->id,
        'report_highlight_id' => $highlightId,
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'original_name' => $suffix.'.pdf',
        'stored_name' => $suffix.'.pdf',
        'disk' => 'local',
        'path' => 'ai-security/'.$suffix.'.pdf',
        'mime_type' => $mime,
        'extension' => $mime === 'application/pdf' ? 'pdf' : 'png',
        'size_bytes' => 100,
        'checksum' => hash('sha256', $suffix),
        'file_type' => $fileType,
        'visibility' => 'private',
        'access_level' => 'restricted',
        'status' => 'active',
        'uploaded_at' => now(),
    ]);
}

function aiSecurityResult(Research $research, ResearchFile $file, User $reviewer, array $overrides = []): AiMetadata
{
    return AiMetadata::create(array_merge([
        'idempotency_key' => 'ai_metadata:'.$file->id,
        'research_id' => $research->id,
        'file_id' => $file->id,
        'file_checksum' => $file->checksum,
        'agency_id' => $research->agency_id,
        'uploaded_by_user_id' => $file->uploaded_by,
        'title' => 'Accepted AI title',
        'abstract' => 'Accepted AI abstract.',
        'authors' => ['Accepted Author'],
        'keywords' => ['accepted'],
        'publication_year' => 2026,
        'category' => 'Governance',
        'review_status' => 'accepted',
        'processing_status' => 'completed',
        'processing_errors' => [],
        'reviewed_by' => $reviewer->id,
        'reviewed_at' => now(),
        'processed_at' => now(),
    ], $overrides));
}

function aiSecurityApplyPayload(Research $research, array $fields = ['title']): array
{
    return [
        'fields' => $fields,
        'expected_updated_at' => $research->fresh()->updated_at?->toISOString(),
    ];
}

test('admin metadata comparison verifies the extraction against the authoritative PDF checksum', function () {
    $agency = aiSecurityAgency('moderation-comparison');
    $uploader = aiSecurityUser($agency, 'moderation-comparison@example.test');
    $research = aiSecurityResearch($agency, $uploader, 'moderation-comparison', 'submitted');
    $file = aiSecurityFile($research, $agency, $uploader, 'moderation-comparison');
    $result = aiSecurityResult($research, $file, $uploader);
    $admin = User::factory()->create([
        'role' => 'super_admin',
        'status' => 'active',
        'two_factor_secret' => encrypt('test-moderation-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['test-recovery-code'])),
        'two_factor_confirmed_at' => now(),
    ]);

    $url = "/api/admin/research/{$research->id}/ai-results";
    $this->actingAs($admin)->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.ai_metadata.current_pdf_verified', true)
        ->assertJsonPath('data.ai_metadata.extracted_title', $result->title);

    $result->update(['file_checksum' => str_repeat('f', 64)]);

    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.ai_metadata.current_pdf_verified', false);
})->group('agency-ai-mongodb');

test('accepted current-file metadata applies to an editable draft and duplicate application is rejected', function () {
    $agency = aiSecurityAgency('apply');
    $admin = aiSecurityUser($agency, 'ai-apply@example.test');
    $research = aiSecurityResearch($agency, $admin, 'apply');
    $file = aiSecurityFile($research, $agency, $admin, 'apply-main');
    $result = aiSecurityResult($research, $file, $admin, [
        'review_status' => 'pending_review',
        'reviewed_by' => null,
        'reviewed_at' => null,
    ]);

    $this->actingAs($admin)
        ->postJson("/api/agency/research/{$research->id}/ai-results/{$result->getKey()}/review", [
            'review_status' => 'accepted',
            'notes' => 'Explicitly accepted in review.',
        ])
        ->assertOk()
        ->assertJsonPath('data.review_status', 'accepted');

    $this->actingAs($admin)
        ->postJson("/api/agency/research/{$research->id}/ai-results/{$result->getKey()}/apply", aiSecurityApplyPayload($research))
        ->assertOk()
        ->assertJsonPath('data.research.title', 'Accepted AI title');

    expect($research->fresh()->title)->toBe('Accepted AI title')
        ->and($result->fresh()->review_status)->toBe('applied');
    $this->assertDatabaseHas('audit_logs', ['event' => 'ai_result.applied', 'auditable_id' => $research->id]);

    $this->actingAs($admin)
        ->postJson("/api/agency/research/{$research->id}/ai-results/{$result->getKey()}/apply", aiSecurityApplyPayload($research))
        ->assertConflict();
})->group('agency-ai-mongodb');

test('a completed PAR run retries only when the current result is confirmed missing', function () {
    config(['queue.default' => 'database', 'queue.connections.database.connection' => config('database.default')]);
    PlatformSetting::updateOrCreate(
        ['key' => PlatformSettingsService::AI_PROCESSING_ENABLED],
        ['value' => 'true', 'type' => 'boolean', 'group' => 'ai', 'label' => 'AI Processing Enabled'],
    );
    app(PlatformSettingsService::class)->forgetCache();
    $agency = aiSecurityAgency('par-result-missing');
    $admin = aiSecurityUser($agency, 'par-result-missing@example.test');
    $research = aiSecurityResearch($agency, $admin, 'par-result-missing', 'draft', 'project-accomplishment');
    $file = aiSecurityFile($research, $agency, $admin, 'par-result-missing', 'project-accomplishment');
    $runs = app(AiPipelineRunManager::class);
    $run = $runs->queuedRun($research, $file, $admin->id);
    $run['status'] = 'completed';
    $run['stages']['ai_metadata']['status'] = 'completed';
    $run['attempt_id'] = (string) str()->uuid();
    $run['attempt_number'] = 1;
    $runs->saveRun($file, $run);
    $result = aiSecurityResult($research, $file, $admin);
    $url = "/api/agency/research/{$research->id}/ai-results";

    $this->actingAs($admin)->postJson("{$url}/process")->assertAccepted()
        ->assertJsonPath('data.reused', true);
    $this->assertDatabaseCount('jobs', 0);
    $result->delete();
    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.current_processing.metadata_result_state', 'missing')
        ->assertJsonPath('data.current_processing.retryable', true);
    $this->postJson("{$url}/process")->assertAccepted()
        ->assertJsonPath('data.processing_id', $run['id'])
        ->assertJsonPath('data.reused', false);
    $this->postJson("{$url}/process")->assertAccepted()->assertJsonPath('data.reused', true);
    $saved = $runs->run($file->fresh());
    expect($saved['attempt_id'])->not->toBe($run['attempt_id'])->and($saved['attempt_number'])->toBe(2);
    $this->assertDatabaseCount('jobs', 1);
})->group('agency-ai-mongodb');

test('an unavailable PAR result store keeps the completed run and does not enqueue', function () {
    PlatformSetting::updateOrCreate(
        ['key' => PlatformSettingsService::AI_PROCESSING_ENABLED],
        ['value' => 'true', 'type' => 'boolean', 'group' => 'ai', 'label' => 'AI Processing Enabled'],
    );
    app(PlatformSettingsService::class)->forgetCache();
    $this->partialMock(PARAiMetadataAvailability::class, fn ($mock) => $mock->shouldReceive('forFile')->times(3)->andReturn('unavailable'));
    $agency = aiSecurityAgency('par-result-unavailable');
    $admin = aiSecurityUser($agency, 'par-result-unavailable@example.test');
    $research = aiSecurityResearch($agency, $admin, 'par-result-unavailable', 'draft', 'project-accomplishment');
    $file = aiSecurityFile($research, $agency, $admin, 'par-result-unavailable', 'project-accomplishment');
    $runs = app(AiPipelineRunManager::class);
    $run = $runs->queuedRun($research, $file, $admin->id);
    $run['status'] = 'completed';
    $runs->saveRun($file, $run);
    $url = "/api/agency/research/{$research->id}/ai-results";

    $this->actingAs($admin)->getJson($url)->assertOk()
        ->assertJsonPath('data.current_processing.metadata_result_state', 'unavailable')
        ->assertJsonPath('data.current_processing.retryable', false);
    $this->postJson("{$url}/process")->assertAccepted()
        ->assertJsonPath('data.reused', true)->assertJsonPath('data.status', 'completed');
    $this->assertDatabaseCount('jobs', 0);
});

test('PAR AI evidence requires a completed current-file run and matching result checksum', function () {
    $agency = aiSecurityAgency('par-evidence');
    $admin = aiSecurityUser($agency, 'par-evidence@example.test');
    $research = aiSecurityResearch($agency, $admin, 'evidence', 'draft', 'project-accomplishment');
    $research->reportDetail()->create(['draft_version' => 3]);
    $file = aiSecurityFile($research, $agency, $admin, 'evidence', 'project-accomplishment');
    $result = aiSecurityResult($research, $file, $admin);
    $runs = app(AiPipelineRunManager::class);
    $run = $runs->queuedRun($research, $file, $admin->id);
    $url = "/api/agency/research/{$research->id}";
    $this->actingAs($admin);

    $file->update(['metadata' => ['ai_processing' => ['run' => $run]]]);
    $this->getJson("{$url}/ai-results")->assertOk()->assertJsonPath('data.metadata_evidence', null);

    $run['status'] = 'completed';
    $run['stages']['ai_metadata']['status'] = 'completed';
    $file->update(['metadata' => ['ai_processing' => ['run' => $run]]]);
    $result->update(['file_checksum' => str_repeat('f', 64)]);
    $this->getJson("{$url}/ai-results")->assertOk()->assertJsonPath('data.metadata_evidence', null);

    $result->update(['file_checksum' => $file->checksum]);
    $this->getJson("{$url}/ai-results")->assertOk()
        ->assertJsonPath('data.metadata_evidence.research_id', $research->id)
        ->assertJsonPath('data.metadata_evidence.file_id', $file->id)
        ->assertJsonPath('data.metadata_evidence.checksum', $file->checksum)
        ->assertJsonPath('data.metadata_evidence.applied_fields', []);

    $this->patchJson($url, ['abstract' => 'Manual metadata', 'expected_draft_version' => 3])
        ->assertOk()->assertJsonPath('data.report_detail.draft_version', 4);
    $applyUrl = "{$url}/ai-results/{$result->getKey()}/apply";
    $this->postJson($applyUrl, ['fields' => ['title'], 'expected_draft_version' => 3])->assertConflict();
    $this->postJson($applyUrl, ['fields' => ['title'], 'expected_draft_version' => 4])
        ->assertOk()->assertJsonPath('data.draft_version', 5);
    $this->getJson("{$url}/ai-results")->assertOk()
        ->assertJsonPath('data.metadata_evidence.applied_fields', ['title']);
    $this->patchJson($url, ['abstract' => 'Stale manual edit', 'expected_draft_version' => 4])->assertConflict();
    $this->patchJson($url, ['title' => 'Manual title', 'expected_draft_version' => 5])->assertOk();
    $this->patchJson($url, ['title' => 'Accepted AI title', 'expected_draft_version' => 6])->assertOk();
    $this->getJson("{$url}/ai-results")->assertOk()
        ->assertJsonPath('data.metadata_evidence.applied_fields', []);

    $file->update(['status' => 'superseded']);
    aiSecurityFile($research, $agency, $admin, 'evidence-replacement', 'project-accomplishment');
    $this->getJson("{$url}/ai-results")->assertOk()->assertJsonPath('data.metadata_evidence', null);
    expect($research->fresh()->abstract)->toBe('Manual metadata');
})->group('agency-ai-mongodb');

test('AI application rejects cross-agency, unreviewed, stale-file and locked research states', function () {
    $agencyA = aiSecurityAgency('deny-a');
    $agencyB = aiSecurityAgency('deny-b');
    $adminA = aiSecurityUser($agencyA, 'ai-deny-a@example.test');
    $adminB = aiSecurityUser($agencyB, 'ai-deny-b@example.test');

    $draft = aiSecurityResearch($agencyA, $adminA, 'deny-draft');
    $main = aiSecurityFile($draft, $agencyA, $adminA, 'deny-main');
    $accepted = aiSecurityResult($draft, $main, $adminA);
    $this->actingAs($adminB)
        ->postJson("/api/agency/research/{$draft->id}/ai-results/{$accepted->getKey()}/apply", aiSecurityApplyPayload($draft))
        ->assertForbidden();

    $unreviewed = aiSecurityResult($draft, $main, $adminA, [
        'idempotency_key' => 'unreviewed:'.$main->id,
        'review_status' => 'pending_review',
        'reviewed_by' => null,
        'reviewed_at' => null,
    ]);
    $this->actingAs($adminA)
        ->postJson("/api/agency/research/{$draft->id}/ai-results/{$unreviewed->getKey()}/apply", aiSecurityApplyPayload($draft))
        ->assertUnprocessable();

    $main->update(['status' => 'archived', 'archived_at' => now()]);
    $replacement = aiSecurityFile($draft, $agencyA, $adminA, 'deny-replacement');
    $this->actingAs($adminA)
        ->postJson("/api/agency/research/{$draft->id}/ai-results/{$accepted->getKey()}/apply", aiSecurityApplyPayload($draft))
        ->assertConflict();
    expect($replacement->fresh()->status)->toBe('active');

    foreach (['submitted', 'approved', 'published', 'archived'] as $status) {
        $locked = aiSecurityResearch($agencyA, $adminA, 'locked-'.$status, $status);
        $lockedFile = aiSecurityFile($locked, $agencyA, $adminA, 'locked-file-'.$status);
        $lockedResult = aiSecurityResult($locked, $lockedFile, $adminA, ['idempotency_key' => 'locked-'.$status]);
        $this->actingAs($adminA)
            ->postJson("/api/agency/research/{$locked->id}/ai-results/{$lockedResult->getKey()}/apply", aiSecurityApplyPayload($locked))
            ->assertForbidden();
    }

    $deleted = aiSecurityResearch($agencyA, $adminA, 'soft-deleted');
    $deleted->delete();
    $this->actingAs($adminA)
        ->postJson("/api/agency/research/{$deleted->id}/ai-results/not-found/apply", ['fields' => ['title'], 'expected_updated_at' => now()->toISOString()])
        ->assertNotFound();
})->group('agency-ai-mongodb');

test('draft concurrency prevents stale AI overwrite and report draft versions advance exactly once', function () {
    $agency = aiSecurityAgency('concurrency');
    $admin = aiSecurityUser($agency, 'ai-concurrency@example.test');
    $research = aiSecurityResearch($agency, $admin, 'stale');
    $file = aiSecurityFile($research, $agency, $admin, 'stale-main');
    $result = aiSecurityResult($research, $file, $admin);
    $staleToken = $research->updated_at?->toISOString();
    $research->forceFill(['title' => 'Newer manual title', 'updated_at' => now()->addSecond()])->saveQuietly();

    $this->actingAs($admin)
        ->postJson("/api/agency/research/{$research->id}/ai-results/{$result->getKey()}/apply", [
            'fields' => ['title'],
            'expected_updated_at' => $staleToken,
        ])
        ->assertConflict();
    expect($research->fresh()->title)->toBe('Newer manual title');

    $report = aiSecurityResearch($agency, $admin, 'terminal', 'draft', 'terminal-report');
    $report->reportDetail()->create(['draft_version' => 2]);
    $reportFile = aiSecurityFile($report, $agency, $admin, 'terminal-main', 'terminal-report');
    $reportResult = aiSecurityResult($report, $reportFile, $admin, ['idempotency_key' => 'terminal-result']);
    $this->actingAs($admin)
        ->postJson("/api/agency/research/{$report->id}/ai-results/{$reportResult->getKey()}/apply", [
            'fields' => ['title'],
            'expected_draft_version' => 2,
        ])
        ->assertOk()
        ->assertJsonPath('data.draft_version', 3);
    expect($report->fresh()->project_report_series_id)->toBeNull();
})->group('agency-ai-mongodb');

test('mandatory audit failure rolls back AI metadata and report version changes', function () {
    $agency = aiSecurityAgency('audit');
    $admin = aiSecurityUser($agency, 'ai-audit@example.test');
    $research = aiSecurityResearch($agency, $admin, 'audit', 'draft', 'terminal-report');
    $detail = $research->reportDetail()->create(['draft_version' => 4]);
    $file = aiSecurityFile($research, $agency, $admin, 'audit-main', 'terminal-report');
    $result = aiSecurityResult($research, $file, $admin);
    $audit = Mockery::mock(RequiredAuditWriter::class);
    $audit->shouldReceive('record')->once()->andThrow(new RuntimeException('forced audit failure'));
    $this->app->instance(RequiredAuditWriter::class, $audit);
    $this->withoutExceptionHandling();

    try {
        $this->actingAs($admin)->postJson("/api/agency/research/{$research->id}/ai-results/{$result->getKey()}/apply", [
            'fields' => ['title'],
            'expected_draft_version' => 4,
        ]);
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('forced audit failure');
    }

    expect($research->fresh()->title)->toBe('Original audit')
        ->and($detail->fresh()->draft_version)->toBe(4)
        ->and($result->fresh()->review_status)->toBe('accepted');
})->group('agency-ai-mongodb');

test('authoritative selection ignores supporting images and PDFs and fails closed on ambiguity', function () {
    $agency = aiSecurityAgency('selection');
    $admin = aiSecurityUser($agency, 'ai-selection@example.test');
    $research = aiSecurityResearch($agency, $admin, 'selection');
    $main = aiSecurityFile($research, $agency, $admin, 'selection-main');
    $highlight = ResearchReportHighlight::create([
        'research_id' => $research->id,
        'title' => 'Supporting evidence',
        'description' => 'AI selector fixture.',
        'is_featured' => false,
        'sort_order' => 1,
    ]);
    aiSecurityFile($research, $agency, $admin, 'supporting-png', 'supporting_document', 'image/png', $highlight->id);
    aiSecurityFile($research, $agency, $admin, 'supporting-jpeg', 'supporting_document', 'image/jpeg', $highlight->id);
    aiSecurityFile($research, $agency, $admin, 'supporting-pdf', 'supporting_document', 'application/pdf', $highlight->id);

    $this->actingAs($admin)
        ->getJson("/api/agency/research/{$research->id}/ai-results")
        ->assertOk()
        ->assertJsonPath('data.authoritative_file.id', $main->id)
        ->assertJsonPath('data.file_selection_error', null);

    aiSecurityFile($research, $agency, $admin, 'ambiguous-main');
    $this->actingAs($admin)
        ->getJson("/api/agency/research/{$research->id}/ai-results")
        ->assertOk()
        ->assertJsonPath('data.authoritative_file', null)
        ->assertJsonPath('data.file_selection_error.code', 'AMBIGUOUS_MAIN_PDF');
});

test('incorrect-agency and archived main files are never selected', function () {
    $agencyA = aiSecurityAgency('file-a');
    $agencyB = aiSecurityAgency('file-b');
    $adminA = aiSecurityUser($agencyA, 'ai-file-a@example.test');
    $adminB = aiSecurityUser($agencyB, 'ai-file-b@example.test');
    $research = aiSecurityResearch($agencyA, $adminA, 'file-scope');
    aiSecurityFile($research, $agencyB, $adminB, 'wrong-agency');

    $this->actingAs($adminA)
        ->getJson("/api/agency/research/{$research->id}/ai-results")
        ->assertOk()
        ->assertJsonPath('data.file_selection_error.code', 'MAIN_PDF_NOT_FOUND');

    $archived = aiSecurityFile($research, $agencyA, $adminA, 'archived-main');
    $archived->update(['status' => 'archived', 'archived_at' => now()]);
    $this->actingAs($adminA)
        ->getJson("/api/agency/research/{$research->id}/ai-results")
        ->assertOk()
        ->assertJsonPath('data.file_selection_error.code', 'MAIN_PDF_NOT_FOUND');
});

test('background retries preserve explicitly reviewed metadata', function () {
    $agency = aiSecurityAgency('retry');
    $admin = aiSecurityUser($agency, 'ai-retry@example.test');
    $research = aiSecurityResearch($agency, $admin, 'retry');
    $file = aiSecurityFile($research, $agency, $admin, 'retry-main');
    $result = aiSecurityResult($research, $file, $admin, ['title' => 'Human accepted title']);

    app(AiPipelineResultWriter::class)->writeAiMetadataResult(
        $research->id,
        $file->id,
        $agency->id,
        $admin->id,
        ['title' => 'Background retry title'],
    );

    expect($result->fresh()->title)->toBe('Human accepted title')
        ->and($result->fresh()->review_status)->toBe('accepted');
})->group('agency-ai-mongodb');
