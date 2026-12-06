<?php

use App\Contracts\MalwareScanner;
use App\Exceptions\MalwareScanException;
use App\Exceptions\PermanentAiPipelineException;
use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\Role;
use App\Models\User;
use App\Services\AiPipelineRunManager;
use App\Services\MalwareScanner\ClamAvMalwareScanner;
use App\Services\QuarantinedUploadStorage;
use App\Services\RequiredAuditWriter;
use App\Services\UploadAuditWriter;
use Aws\S3\S3Client;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

function integrityAgency(string $suffix): Agency
{
    return Agency::create([
        'slug' => "integrity-{$suffix}-".str()->random(6),
        'name' => "Integrity {$suffix}",
        'short_name' => str($suffix)->upper()->limit(12, '')->toString(),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

function integrityUser(Agency $agency): User
{
    $user = User::factory()->create([
        'agency_id' => $agency->id,
        'role' => 'agency_admin',
        'status' => 'active',
    ]);
    $role = Role::updateOrCreate(
        ['slug' => 'agency_admin'],
        [
            'name' => 'Agency Admin',
            'display_name' => 'Agency Admin',
            'is_system' => true,
            'is_active' => true,
        ],
    );
    $user->roles()->syncWithoutDetaching([$role->id => ['assigned_at' => now()]]);

    return $user;
}

function integrityReportPayload(string $category = 'Terminal Report'): array
{
    return [
        'title' => "Complete {$category}",
        'abstract' => 'A complete report for upload and submission integrity testing.',
        'publication_year' => (int) now()->year,
        'category' => $category,
        'sdg_tags' => ['SDG 9'],
        'report_details' => [
            'reporting_period' => $category === 'Terminal Report' ? 'Final' : 'Q2',
            'project_start_date' => now()->startOfYear()->toDateString(),
            'project_end_date' => now()->endOfYear()->toDateString(),
            'allotted_budget' => 1000,
            'released_amount' => 1000,
            'obligated_amount' => 900,
            'utilized_amount' => 800,
            'physical_accomplishment_percent' => 100,
            'financial_as_of_date' => now()->toDateString(),
            'pap_categories' => ['Research and Development'],
            'pap_description' => 'Regional research and development program.',
            'beneficiary_sectors' => ['government'],
            'last_wizard_step' => 'review',
        ],
        'performance_items' => [[
            'project_name' => 'Complete approved outputs',
            'target_numeric_value' => 10,
            'actual_numeric_value' => 10,
            'unit' => 'outputs',
            'accomplishment_percentage' => 100,
            'project_status' => 'completed',
        ]],
        'report_highlights' => [[
            'title' => 'Outputs completed',
            'description' => 'All approved outputs were completed and documented for the reporting period.',
            'is_featured' => true,
        ]],
    ];
}

/** @return array{Agency, User, Research} */
function integrityReportContext(string $suffix, string $category = 'Terminal Report'): array
{
    $agency = integrityAgency($suffix);
    $user = integrityUser($agency);
    $research = Research::create([
        'slug' => "integrity-{$suffix}-report",
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'title' => "Integrity {$suffix} report",
        'abstract' => 'Report integrity test record.',
        'publication_year' => (int) now()->year,
        'category' => $category,
        'sdgs' => ['SDG 9'],
        'status' => 'draft',
        'access_level' => 'restricted',
    ]);
    $research->reportDetail()->create(integrityReportPayload($category)['report_details']);
    $research->performanceItems()->create(integrityReportPayload($category)['performance_items'][0]);
    $research->reportHighlights()->create(integrityReportPayload($category)['report_highlights'][0]);

    return [$agency, $user, $research->fresh(['reportDetail'])];
}

beforeEach(function () {
    Storage::fake('local');
    Bus::fake();
});

function parReplacementFixture(): array
{
    [, $user, $research] = integrityReportContext('par-replace', 'Project Accomplishment Report');
    $research->update(['document_type' => 'project-accomplishment']);
    $research->reportDetail()->update(['draft_version' => 4]);
    $file = $research->files()->create([
        'agency_id' => $user->agency_id, 'uploaded_by' => $user->id,
        'original_name' => 'original.pdf', 'stored_name' => 'original.pdf',
        'disk' => 'local', 'path' => "research/{$research->id}/original.pdf",
        'mime_type' => 'application/pdf', 'extension' => 'pdf',
        'size_bytes' => 32, 'checksum' => hash('sha256', 'old'),
        'file_type' => 'project-accomplishment', 'status' => 'active',
        'visibility' => 'private', 'access_level' => 'restricted',
    ]);
    Storage::disk('local')->put($file->path, 'old');

    return [$user, $research, $file];
}

test('PAR draft and submission validation retain every indexed issue without committing invalid writes', function () {
    [$user, $research] = parReplacementFixture();
    $id = $research->id;
    $this->actingAs($user);
    $this->patchJson("/api/agency/research/{$id}", [
        'expected_draft_version' => 4,
        'performance_items' => [
            ['target_numeric_value' => -1, 'actual_numeric_value' => -1],
            ['target_numeric_value' => -2],
        ],
        'par_corrective_actions' => [
            ['owner' => str_repeat('x', 256)],
            ['due_date' => 'not-a-date'],
        ],
        'report_details' => ['released_amount' => -1, 'pap_description' => []],
    ])->assertUnprocessable()->assertJsonValidationErrors([
        'performance_items.0.target_numeric_value', 'performance_items.0.actual_numeric_value',
        'performance_items.1.target_numeric_value', 'par_corrective_actions.0.owner',
        'par_corrective_actions.1.due_date', 'report_details.released_amount', 'report_details.pap_description',
    ]);
    expect($research->reportDetail()->first()->draft_version)->toBe(4);

    $research->performanceItems()->delete();
    foreach ([0, 1] as $index) {
        $research->performanceItems()->create(['sort_order' => $index, 'target_numeric_value' => 0]);
        $research->parCorrectiveActions()->create(['sort_order' => $index, 'description' => 'Corrective action', 'status' => 'planned']);
    }
    $this->postJson("/api/agency/research/{$id}/submit", ['expected_draft_version' => 4])
        ->assertUnprocessable()->assertJsonValidationErrors([
            'sections.performance.performanceProjects.0.targetNumericValue',
            'sections.performance.performanceProjects.0.actualNumericValue',
            'sections.performance.performanceProjects.1.targetNumericValue',
            'sections.highlights.correctiveActions.0.owner',
            'sections.highlights.correctiveActions.1.owner',
        ]);
    expect($research->fresh()->status)->toBe('draft')
        ->and($research->reportDetail()->first()->draft_version)->toBe(4);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'research.submitted', 'auditable_id' => $id]);
});

function parReplacementInput(ResearchFile $file, array $overrides = []): array
{
    return array_replace([
        'file' => testPdfUpload('replacement.pdf', 32),
        'expected_draft_version' => 4, 'expected_main_file_id' => $file->id,
        'operation_id' => (string) str()->uuid(),
    ], $overrides);
}

test('PAR replacement switches authority increments once and retains the superseded object', function () {
    [$user, $research, $old] = parReplacementFixture();
    $path = "/api/agency/research/{$research->id}/par-main-pdf";
    $input = parReplacementInput($old);
    $this->actingAs($user);
    $newId = $this->postJson($path, $input)->assertCreated()
        ->assertJsonPath('data.draft_version', 5)
        ->assertJsonPath('data.file.operation_id', $input['operation_id'])
        ->assertJsonMissingPath('data.file.path')->json('data.file.id');
    $this->getJson($path)->assertOk()->assertJsonPath('data.file.id', $newId)
        ->assertJsonPath('data.file.operation_id', $input['operation_id']);
    $this->postJson($path, parReplacementInput($old))->assertConflict();
    $this->deleteJson("/api/agency/research/{$research->id}/files/{$old->id}")->assertForbidden();
    $this->get("/api/agency/research/{$research->id}/files/{$newId}/download")->assertOk();

    $file = ResearchFile::findOrFail($newId);
    expect($old->fresh()->status)->toBe('superseded')
        ->and($research->files()->where('status', 'active')->count())->toBe(1)
        ->and($research->reportDetail()->first()->draft_version)->toBe(5)
        ->and(hash('sha256', Storage::disk('local')->get($file->path)))->toBe($file->checksum)
        ->and(fn () => app(AiPipelineRunManager::class)->assertCurrent($research->id, $old->id, $user->agency_id, $old->checksum))->toThrow(PermanentAiPipelineException::class);
    expect(app(AiPipelineRunManager::class)->assertCurrent($research->id, $file->id, $user->agency_id, $file->checksum)->id)->toBe($newId);
    Storage::disk('local')->assertExists($old->path);
    $this->assertDatabaseHas('audit_logs', ['event' => 'research_file.main_pdf_replaced', 'auditable_id' => $newId]);
});

test('protected PARs cannot be replaced', function (string $status) {
    [$user, $research, $old] = parReplacementFixture();
    $research->update(['status' => $status, 'archived_at' => $status === 'archived' ? now() : null]);
    $this->actingAs($user)->postJson("/api/agency/research/{$research->id}/par-main-pdf", parReplacementInput($old))->assertForbidden();
    expect($old->fresh()->status)->toBe('active');
})->with(['submitted', 'approved', 'published', 'archived']);

test('replacement rejects foreign users or stale target before scanning', function () {
    [$user, $research, $old] = parReplacementFixture();
    $scanner = Mockery::mock(MalwareScanner::class);
    $scanner->shouldNotReceive('scan');
    $this->app->instance(MalwareScanner::class, $scanner);
    $path = "/api/agency/research/{$research->id}/par-main-pdf";
    $foreign = integrityUser(integrityAgency('par-foreign'));
    $this->actingAs($foreign)->postJson($path, parReplacementInput($old))->assertForbidden();
    $this->getJson($path)->assertForbidden();
    $this->actingAs($user)->postJson($path, parReplacementInput($old, ['expected_main_file_id' => $old->id + 100]))->assertConflict();
    $this->postJson($path, parReplacementInput($old, ['expected_draft_version' => 3]))->assertConflict();
    expect($old->fresh()->status)->toBe('active');
});

test('replacement failures keep the original file usable and clean the candidate', function (string $failure, int $status) {
    [$user, $research, $old] = parReplacementFixture();
    $path = "/api/agency/research/{$research->id}/par-main-pdf";
    $input = parReplacementInput($old);
    if ($failure === 'bad-envelope') {
        $input['file'] = UploadedFile::fake()->createWithContent('broken.pdf', "%PDF-1.4\nno trailer");
    } elseif ($failure === 'oversized') {
        $input['file'] = testPdfUpload('too-large.pdf', 11 * 1024);
    } elseif ($failure === 'malware' || $failure === 'scanner-outage' || $failure === 'concurrent-edit') {
        $scanner = Mockery::mock(MalwareScanner::class);
        $scanner->shouldReceive('scan')->once()->andReturnUsing(function () use ($failure, $research): array {
            if ($failure === 'scanner-outage') {
                throw new MalwareScanException('scanner_unavailable');
            }
            if ($failure === 'concurrent-edit') {
                $research->reportDetail()->update(['draft_version' => 5]);
            }

            return ['clean' => $failure !== 'malware', 'active' => true, 'engine' => 'mock', 'signatures' => []];
        });
        $this->app->instance(MalwareScanner::class, $scanner);
    } elseif ($failure === 'promotion') {
        $storage = Mockery::mock(QuarantinedUploadStorage::class)->makePartial();
        $storage->shouldReceive('promoteScanned')->once()->andReturn(false);
        $this->app->instance(QuarantinedUploadStorage::class, $storage);
    } elseif ($failure === 'destination-mismatch') {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'altered destination');
        rewind($stream);
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('exists')->once()->andReturn(false);
        $disk->shouldReceive('writeStream')->once()->andReturn(true);
        $disk->shouldReceive('readStream')->once()->andReturn($stream);
        $disk->shouldReceive('delete')->once()->andReturn(true);
        Storage::set('par2_mismatched_destination', $disk);
        config(['rikms.uploads.storage_disk' => 'par2_mismatched_destination']);
    } elseif ($failure === 'quarantine') {
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->once()->andThrow(new RuntimeException('Quarantine unavailable.'));
        $disk->shouldReceive('exists')->once()->andReturn(false);
        Storage::set('par2_failed_quarantine', $disk);
        config(['rikms.uploads.quarantine_disk' => 'par2_failed_quarantine']);
    } elseif ($failure === 'audit' || $failure === 'database') {
        $audit = Mockery::mock(UploadAuditWriter::class);
        $audit->shouldReceive('record')->once()->andThrow(
            $failure === 'audit'
                ? new RuntimeException('Required audit could not be persisted.')
                : new QueryException('mysql', 'INSERT', [], new PDOException('Synthetic database failure.')),
        );
        $this->app->instance(UploadAuditWriter::class, $audit);
    }
    $this->actingAs($user)->postJson($path, $input)->assertStatus($status);
    $this->getJson($path)->assertOk()->assertJsonPath('data.file.id', $old->id)
        ->assertJsonPath('data.draft_version', $failure === 'concurrent-edit' ? 5 : 4);
    $this->get("/api/agency/research/{$research->id}/files/{$old->id}/download")->assertOk();
    expect($research->files()->count())->toBe(1)
        ->and(Storage::disk('local')->allFiles('research'))->toBe([$old->path]);
})->with([
    'malware' => ['malware', 422], 'scanner outage' => ['scanner-outage', 422],
    'PDF envelope' => ['bad-envelope', 422], 'upload limit' => ['oversized', 422],
    'promotion failure' => ['promotion', 500], 'audit rollback' => ['audit', 500],
    'destination integrity mismatch' => ['destination-mismatch', 500],
    'quarantine unavailable' => ['quarantine', 500],
    'database failure' => ['database', 500], 'concurrent edit during scan' => ['concurrent-edit', 409],
]);

test('PAR replacement promotes real ClamAV scanned bytes between disposable S3 buckets', function () {
    if (env('RIKMS_PAR2_REAL_UPLOAD') !== '1') {
        $this->markTestSkipped('Disposable ClamAV and S3 integration services are required.');
    }
    [$user, $research, $old] = parReplacementFixture();
    $endpoint = (string) env('RIKMS_TEST_S3_ENDPOINT');
    if (! preg_match('~^http://127\.0\.0\.1:[0-9]+$~', $endpoint)) {
        throw new RuntimeException('The disposable S3 endpoint must be on loopback.');
    }
    $s3 = [
        'key' => 'test', 'secret' => 'test', 'region' => 'us-east-1',
        'endpoint' => $endpoint, 'use_path_style_endpoint' => true,
    ];
    $client = new S3Client([
        'version' => 'latest', 'region' => $s3['region'], 'endpoint' => $endpoint,
        'use_path_style_endpoint' => true, 'credentials' => ['key' => 'test', 'secret' => 'test'],
    ]);
    $suffix = str()->lower(str()->random(12));
    foreach (['quarantine', 'storage'] as $disk) {
        $bucket = 'rikms-par2-'.$disk.'-'.$suffix;
        $client->createBucket(['Bucket' => $bucket]);
        config(["filesystems.disks.par2_{$disk}" => [...$s3, 'driver' => 's3', 'bucket' => $bucket, 'visibility' => 'private', 'throw' => true]]);
    }
    config([
        'rikms.uploads.quarantine_disk' => 'par2_quarantine',
        'rikms.uploads.storage_disk' => 'par2_storage',
        'rikms.uploads.clamav_host' => '127.0.0.1',
        'rikms.uploads.clamav_port' => (int) env('RIKMS_TEST_CLAMAV_PORT'),
        'rikms.uploads.clamav_timeout_seconds' => 20,
        'rikms.uploads.clamav_stream_max_length_mb' => 100,
    ]);
    $this->app->instance(MalwareScanner::class, new ClamAvMalwareScanner);
    $path = "/api/agency/research/{$research->id}/par-main-pdf";
    $newId = $this->actingAs($user)->postJson($path, parReplacementInput($old))->assertCreated()
        ->assertJsonPath('data.draft_version', 5)->json('data.file.id');
    $new = ResearchFile::findOrFail($newId);
    expect(Storage::disk('par2_storage')->get($new->path))->toBe(testPdfContent(32768))
        ->and(Storage::disk('par2_quarantine')->allFiles())->toBe([])
        ->and($old->fresh()->status)->toBe('superseded');
    Storage::disk('local')->assertExists($old->path);
});

test('a keyed PAR create returns the original draft after a lost response without repeating side effects', function () {
    $agency = integrityAgency('keyed-par');
    $admin = integrityUser($agency);
    $otherAdmin = integrityUser($agency);
    $foreign = integrityUser(integrityAgency('foreign-key'));
    $key = ['Idempotency-Key' => (string) str()->uuid()];
    $route = '/api/agency/research/reports/project-accomplishment';
    $payload = integrityReportPayload('Project Accomplishment Report');

    $created = $this->actingAs($admin)->postJson($route, $payload, $key)
        ->assertCreated()->assertJsonPath('meta.idempotency_replayed', false)->json('data');
    $this->postJson($route, [...$payload, 'title' => 'Edited after response loss'], $key)
        ->assertOk()->assertJsonPath('meta.idempotency_replayed', true)
        ->assertJsonPath('data.id', $created['id'])->assertJsonPath('data.title', $payload['title'])
        ->assertJsonPath('data.report_detail.draft_version', 1);
    expect(Research::where('uploaded_by', $admin->id)->count())->toBe(1)
        ->and(AuditLog::where('event', 'research.created')->where('auditable_id', $created['id'])->count())->toBe(1);

    $otherId = $this->actingAs($otherAdmin)->postJson($route, $payload, $key)
        ->assertCreated()->json('data.id');
    expect($otherId)->not->toBe($created['id']);
    $this->actingAs($foreign)->postJson($route, $payload, $key)
        ->assertCreated()->assertJsonPath('data.agency_id', $foreign->agency_id);
    $this->actingAs($admin)->postJson($route, $payload, ['Idempotency-Key' => 'invalid'])->assertUnprocessable();
});

test('a PAR can retry a rejected PDF and rejected submission on its saved draft version', function () {
    $user = integrityUser(integrityAgency('retry-par'));
    $route = '/api/agency/research/reports/project-accomplishment';
    $payload = integrityReportPayload('Project Accomplishment Report');
    $payload['report_details']['reporting_period'] = null;
    $this->actingAs($user);
    $id = $this->postJson($route, $payload, ['Idempotency-Key' => (string) str()->uuid()])
        ->assertCreated()->assertJsonPath('data.report_detail.draft_version', 1)->json('data.id');
    $this->postJson("/api/agency/research/{$id}/files", [
        'file' => testPdfUpload('wrong-slot.pdf', 32), 'file_type' => 'terminal-report',
    ])->assertUnprocessable();
    $this->getJson("/api/agency/research/{$id}")->assertOk()->assertJsonPath('data.report_detail.draft_version', 1);
    $this->patchJson("/api/agency/research/{$id}", [...$payload, 'expected_draft_version' => 1])
        ->assertOk()->assertJsonPath('data.report_detail.draft_version', 2);
    $this->postJson("/api/agency/research/{$id}/files", [
        'file' => testPdfUpload('retry.pdf', 32), 'file_type' => 'project-accomplishment',
        'expected_draft_version' => 2,
    ])->assertCreated()->assertJsonPath('data.draft_version', 3);
    $this->getJson("/api/agency/research/{$id}")->assertOk()->assertJsonCount(1, 'data.files');
    $this->postJson("/api/agency/research/{$id}/submit", ['expected_draft_version' => 3])->assertUnprocessable();
    $payload['report_details']['reporting_period'] = 'Q2';
    $this->patchJson("/api/agency/research/{$id}", [...$payload, 'expected_draft_version' => 3])
        ->assertOk()->assertJsonPath('data.report_detail.draft_version', 4);
    $this->postJson("/api/agency/research/{$id}/submit", ['expected_draft_version' => 3])->assertConflict();
    $this->postJson("/api/agency/research/{$id}/submit", ['expected_draft_version' => 4])->assertOk();
    $this->getJson("/api/agency/research/{$id}")->assertOk()->assertJsonPath('data.status', 'submitted');
    $this->postJson("/api/agency/research/{$id}/submit", ['expected_draft_version' => 3])->assertForbidden();
    expect(AuditLog::where('event', 'research.submitted')->where('auditable_id', $id)->count())->toBe(1);
});

test('a PAR versions normalized child edits once', function () {
    [$user, $research] = parReplacementFixture();
    $url = "/api/agency/research/{$research->id}";
    $first = $research->performanceItems()->firstOrFail();
    $this->actingAs($user);
    $action = ['description' => 'Verify indicator', 'owner' => 'Monitoring team', 'status' => 'planned'];
    $this->patchJson($url, ['par_corrective_actions' => [$action]])
        ->assertUnprocessable()->assertJsonValidationErrors('expected_draft_version');
    $this->patchJson($url, ['expected_draft_version' => 4, 'par_corrective_actions' => [$action]])
        ->assertOk()->assertJsonPath('data.report_detail.draft_version', 5);
    $action['id'] = $research->parCorrectiveActions()->sole()->id;
    $this->patchJson($url, ['expected_draft_version' => 5, 'par_corrective_actions' => [$action]])
        ->assertOk()->assertJsonPath('data.report_detail.draft_version', 5);
    $this->patchJson($url, ['expected_draft_version' => 5, 'report_details' => ['period_allotted_budget' => 10]])
        ->assertOk()->assertJsonPath('data.report_detail.draft_version', 6);
    $this->patchJson($url, ['expected_draft_version' => 6, 'performance_items' => [[
        'id' => $first->id, 'project_name' => $first->project_name, 'target_numeric_value' => 10, 'actual_numeric_value' => 9, 'sort_order' => 1,
    ]]])
        ->assertOk()->assertJsonPath('data.report_detail.draft_version', 7);
    $this->patchJson($url, ['expected_draft_version' => 6, 'par_corrective_actions' => []])->assertConflict();
    $this->patchJson($url, ['expected_draft_version' => 7, 'par_corrective_actions' => []])
        ->assertOk()->assertJsonPath('data.report_detail.draft_version', 8);
});

test('a PAR child update and version roll back when required audit fails', function () {
    [$user, $research] = parReplacementFixture();
    $writer = Mockery::mock(RequiredAuditWriter::class);
    $writer->shouldReceive('record')->once()->andThrow(new RuntimeException('Required audit unavailable'));
    $this->app->instance(RequiredAuditWriter::class, $writer);
    $this->actingAs($user)->patchJson("/api/agency/research/{$research->id}", ['expected_draft_version' => 4, 'performance_items' => []])->assertServerError();
    expect($research->performanceItems()->count())->toBe(1)
        ->and($research->reportDetail()->value('draft_version'))->toBe(4);
});

test('PAR supporting file attachment and removal share the draft token', function () {
    [$user, $research] = parReplacementFixture();
    $url = "/api/agency/research/{$research->id}";
    $highlight = $research->reportHighlights()->sole();
    $this->actingAs($user);
    $id = $this->postJson("{$url}/highlights/{$highlight->id}/files", [
        'file' => testPdfUpload('support.pdf'), 'expected_draft_version' => 4,
    ])->assertCreated()->assertJsonPath('data.draft_version', 5)->json('data.id');
    $this->deleteJson("{$url}/files/{$id}", ['expected_draft_version' => 4])->assertConflict();
    $this->deleteJson("{$url}/files/{$id}", ['expected_draft_version' => 5])
        ->assertOk()->assertJsonPath('data.draft_version', 6);
    expect(ResearchFile::findOrFail($id)->status)->toBe('archived');
});

test('PAR final submission rejects invalid authoritative file state', function (string $case) {
    [$user, $research, $file] = parReplacementFixture();
    match ($case) {
        'missing' => $file->delete(),
        'duplicate' => $file->replicate()->fill(['checksum' => str_repeat('f', 64), 'path' => 'duplicate.pdf'])->save(),
        'supporting' => $file->update(['report_highlight_id' => $research->reportHighlights()->sole()->id]),
        'wrong agency' => $file->update(['agency_id' => integrityAgency('foreign-final')->id]),
        'wrong role' => $file->update(['file_type' => 'research_document']),
        'wrong MIME' => $file->update(['mime_type' => 'image/png']),
        'archived' => $file->update(['status' => 'archived', 'archived_at' => now()]),
        'superseded' => $file->update(['status' => 'superseded']),
    };

    $this->actingAs($user)->postJson("/api/agency/research/{$research->id}/submit", ['expected_draft_version' => 4])
        ->assertUnprocessable()->assertJsonValidationErrors('sections.details.uploadedFile');
    $this->assertDatabaseMissing('audit_logs', ['event' => 'research.submitted', 'auditable_id' => $research->id]);
})->with(['missing', 'duplicate', 'supporting', 'wrong agency', 'wrong role', 'wrong MIME', 'archived', 'superseded']);

test('forged and mismatched report file types are rejected before persistence', function (string $category, string $forgedType) {
    [, $user, $research] = integrityReportContext(str()->random(8), $category);

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/files", [
            'file' => testPdfUpload('forged.pdf', 32),
            'file_type' => $forgedType,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['file_type']);

    expect(ResearchFile::query()->where('research_id', $research->id)->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'Terminal Report labeled as PAR' => ['Terminal Report', 'project-accomplishment'],
    'PAR labeled as Terminal Report' => ['Project Accomplishment Report', 'terminal-report'],
    'unsupported role' => ['Terminal Report', 'policy_brief'],
]);

test('cross-agency users cannot upload a main report PDF', function () {
    [, , $research] = integrityReportContext('cross-agency-owner');
    $outsider = integrityUser(integrityAgency('cross-agency-outsider'));

    $this->actingAs($outsider)
        ->postJson("/api/agency/research/{$research->id}/files", [
            'file' => testPdfUpload('outside.pdf', 32),
            'file_type' => 'terminal-report',
        ])
        ->assertForbidden();

    expect(ResearchFile::query()->where('research_id', $research->id)->count())->toBe(0);
});

test('a report version permits only one active main PDF', function () {
    [, $user, $research] = integrityReportContext('one-main-pdf');

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/files", [
            'file' => testPdfUpload('official.pdf', 32),
            'file_type' => 'terminal-report',
        ])
        ->assertCreated();

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/files", [
            'file' => testPdfUpload('replacement.pdf', 48),
            'file_type' => 'terminal-report',
        ])
        ->assertStatus(409)
        ->assertJsonPath('message', 'An active main PDF already exists. Remove it before uploading a replacement.');

    expect(ResearchFile::query()
        ->where('research_id', $research->id)
        ->where('status', 'active')
        ->whereNull('archived_at')
        ->count())->toBe(1);
});

test('submitted reports reject official PDF replacement while a revision accepts its own PDF', function () {
    [, $user, $research] = integrityReportContext('submitted-main-pdf');

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/files", [
            'file' => testPdfUpload('official.pdf', 32),
            'file_type' => 'terminal-report',
        ])
        ->assertCreated();

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/submit", [
            'expected_draft_version' => $research->fresh()->reportDetail?->draft_version,
        ])
        ->assertOk();

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/files", [
            'file' => testPdfUpload('post-submit.pdf', 48),
            'file_type' => 'terminal-report',
        ])
        ->assertForbidden();

    $research->forceFill(['status' => 'published', 'published_at' => now()])->save();
    $revisionId = $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/revision")
        ->assertCreated()
        ->json('data.id');

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$revisionId}/files", [
            'file' => testPdfUpload('revision-official.pdf', 48),
            'file_type' => 'terminal-report',
        ])
        ->assertCreated();

    expect(ResearchFile::query()->where('research_id', $research->id)->count())->toBe(1)
        ->and(ResearchFile::query()->where('research_id', $revisionId)->count())->toBe(1);
});

test('stale report submission returns 409 without changing workflow status', function () {
    [, $user, $research] = integrityReportContext('stale-submit');
    $version = $research->reportDetail?->draft_version;

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/files", [
            'file' => testPdfUpload('official.pdf', 32),
            'file_type' => 'terminal-report',
        ])
        ->assertCreated();

    $this->actingAs($user)
        ->patchJson("/api/agency/research/{$research->id}", [
            'expected_draft_version' => $version,
            'report_details' => ['last_wizard_step' => 'review'],
        ])
        ->assertOk();

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/submit", [
            'expected_draft_version' => $version,
        ])
        ->assertStatus(409)
        ->assertJsonPath('errors.expected_draft_version.0', 'The draft has changed since it was loaded.');

    expect($research->fresh()->status)->toBe('draft')
        ->and($research->fresh()->submitted_at)->toBeNull();
});

test('mandatory audit failure rolls back report submission', function () {
    [, $user, $research] = integrityReportContext('audit-rollback');
    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/files", [
            'file' => testPdfUpload('official.pdf', 32),
            'file_type' => 'terminal-report',
        ])
        ->assertCreated();

    $writer = Mockery::mock(RequiredAuditWriter::class);
    $writer->shouldReceive('record')->once()->andThrow(new RuntimeException('Audit database unavailable.'));
    $this->app->instance(RequiredAuditWriter::class, $writer);

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/submit", [
            'expected_draft_version' => $research->fresh()->reportDetail?->draft_version,
        ])
        ->assertStatus(500);

    expect($research->fresh()->status)->toBe('draft')
        ->and($research->fresh()->submitted_at)->toBeNull();
    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'research.submitted',
        'auditable_id' => $research->id,
    ]);
});

test('successful report submission commits its required audit record', function () {
    [, $user, $research] = integrityReportContext('audit-success');
    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/files", [
            'file' => testPdfUpload('official.pdf', 32),
            'file_type' => 'terminal-report',
        ])
        ->assertCreated();

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/submit", [
            'expected_draft_version' => $research->fresh()->reportDetail?->draft_version,
        ])
        ->assertOk();

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'research.submitted',
        'auditable_type' => (new Research)->getMorphClass(),
        'auditable_id' => $research->id,
    ]);
});

test('PAR submission requires no AI result abstract or public metadata selections', function () {
    [$user, $research, $file] = parReplacementFixture();
    $research->update([
        'abstract' => null,
        'public_metadata' => [],
        'public_metadata_fields' => [],
    ]);

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/submit", [
            'expected_draft_version' => 4,
        ])
        ->assertOk();

    $saved = $research->fresh();
    expect($saved->status)->toBe('submitted')
        ->and($saved->published_at)->toBeNull()
        ->and($saved->abstract)->toBeNull()
        ->and($saved->public_metadata_fields)->toBe([])
        ->and($saved->public_metadata)->toBe([])
        ->and(data_get($file->fresh()->metadata, 'ai_processing.run'))->toBeNull();
});

test('manually saved PAR metadata survives reload while SDG remains required', function () {
    [$user, $research, $file] = parReplacementFixture();
    $url = "/api/agency/research/{$research->id}";

    $this->actingAs($user)->patchJson($url, [
        'expected_draft_version' => 4,
        'title' => 'Verified project accomplishments',
        'abstract' => 'Manually verified against the official project report.',
        'sdgs' => [],
        'public_metadata_fields' => [],
        'public_metadata' => [],
    ])->assertOk()->assertJsonPath('data.report_detail.draft_version', 5);

    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.title', 'Verified project accomplishments')
        ->assertJsonPath('data.abstract', 'Manually verified against the official project report.')
        ->assertJsonPath('data.public_metadata_fields', [])
        ->assertJsonPath('data.report_detail.draft_version', 5);

    $this->postJson("{$url}/submit", ['expected_draft_version' => 5])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sections.sdg-tagging.selectedSDGs');

    expect($research->fresh(['reportDetail'])->reportDetail->draft_version)->toBe(5)
        ->and($research->fresh()->status)->toBe('draft')
        ->and(data_get($file->fresh()->metadata, 'ai_processing.run'))->toBeNull();
});

test('PAR metadata rejects missing and stale versions and skips a true no-op', function () {
    [$user, $research, $file] = parReplacementFixture();
    $url = "/api/agency/research/{$research->id}";
    $this->actingAs($user);

    $this->patchJson($url, ['title' => 'Missing version'])->assertUnprocessable()
        ->assertJsonValidationErrors('expected_draft_version');
    $this->patchJson($url, ['title' => $research->title, 'expected_draft_version' => 4])
        ->assertOk()->assertJsonPath('data.report_detail.draft_version', 4);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'research.updated', 'auditable_id' => $research->id]);

    $this->patchJson($url, ['title' => 'Manual update', 'expected_draft_version' => 4])
        ->assertOk()->assertJsonPath('data.report_detail.draft_version', 5);
    $this->patchJson($url, ['title' => 'Stale update', 'expected_draft_version' => 4])->assertConflict();
    $this->patchJson($url, [
        'title' => 'Different PDF checksum',
        'expected_draft_version' => 5,
        'expected_ai_file_id' => $file->id,
        'expected_ai_file_checksum' => str_repeat('f', 64),
    ])->assertConflict();

    expect($research->fresh()->title)->toBe('Manual update')
        ->and($research->reportDetail()->value('draft_version'))->toBe(5)
        ->and(AuditLog::where('event', 'research.updated')->where('auditable_id', $research->id)->count())->toBe(1);
});

test('PAR metadata audit failure rolls back the metadata and version', function () {
    [$user, $research] = parReplacementFixture();
    $writer = Mockery::mock(RequiredAuditWriter::class);
    $writer->shouldReceive('record')->once()->andThrow(new RuntimeException('Required audit unavailable'));
    $this->app->instance(RequiredAuditWriter::class, $writer);

    $this->actingAs($user)->patchJson("/api/agency/research/{$research->id}", [
        'abstract' => 'This edit must roll back.',
        'expected_draft_version' => 4,
    ])->assertServerError();

    expect($research->fresh()->abstract)->toBe($research->abstract)
        ->and($research->reportDetail()->value('draft_version'))->toBe(4);
});

test('PAR metadata text cannot implicitly broaden public visibility', function () {
    [$user, $research] = parReplacementFixture();
    $research->update(['public_metadata_fields' => ['title'], 'public_metadata' => []]);

    $this->actingAs($user)->patchJson("/api/agency/research/{$research->id}", [
        'abstract' => 'Agency-only text',
        'public_metadata' => [
            ['key' => 'abstract', 'label' => 'Abstract', 'value' => 'Agency-only text'],
        ],
        'expected_draft_version' => 4,
    ])->assertOk()->assertJsonPath('data.report_detail.draft_version', 5)
        ->assertJsonPath('data.public_metadata_fields', ['title'])
        ->assertJsonPath('data.public_metadata', []);
});

test('PAR supplementary text is encrypted, versioned and independent of public visibility', function () {
    [$user, $research] = parReplacementFixture();
    $research->update(['access_level' => 'private', 'embargo_until' => now()->addDays(30), 'external_url' => 'https://example.test/report']);
    $url = "/api/agency/research/{$research->id}";
    $text = 'Synthetic internal methodology for the owning agency.';
    $patch = [
        'par_supplementary_metadata' => ['methodology' => $text],
        'public_metadata_fields' => ['title'],
        'public_metadata' => [],
    ];

    $this->actingAs($user)->patchJson($url, [...$patch, 'expected_draft_version' => 4])
        ->assertOk()->assertJsonPath('data.report_detail.draft_version', 5)
        ->assertJsonPath('data.par_supplementary_metadata.methodology', $text)
        ->assertJsonPath('data.access_level', 'private')
        ->assertJsonPath('data.embargo_until', now()->addDays(30)->toDateString())
        ->assertJsonPath('data.external_url', 'https://example.test/report');
    $this->getJson($url)->assertOk()->assertJsonPath('data.par_supplementary_metadata.methodology', $text);
    $this->patchJson($url, [...$patch, 'expected_draft_version' => 5])
        ->assertOk()->assertJsonPath('data.report_detail.draft_version', 5);
    $this->patchJson($url, ['expected_draft_version' => 4, 'par_supplementary_metadata' => ['methodology' => null]])
        ->assertConflict();

    $saved = $research->fresh();
    expect($saved->getRawOriginal('par_supplementary_metadata'))->toBeString()->not->toContain($text);
    expect($saved->toArray())->not->toHaveKey('par_supplementary_metadata');
    $audit = AuditLog::where('auditable_id', $research->id)->where('event', 'research.updated')->sole();
    expect(json_encode($audit))->not->toContain($text);

    $saved->update(['status' => 'published', 'access_level' => 'restricted']);
    $this->getJson("/api/public/research/{$research->id}")->assertOk()
        ->assertJsonMissingPath('data.par_supplementary_metadata')->assertDontSee($text);
});
