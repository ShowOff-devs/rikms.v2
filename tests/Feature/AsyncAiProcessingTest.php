<?php

use App\Exceptions\PermanentAiPipelineException;
use App\Jobs\ClassifyResearchSdgJob;
use App\Jobs\ExtractResearchMetadataJob;
use App\Jobs\ParsePdfDocumentJob;
use App\Models\Agency;
use App\Models\Mongo\AiMetadata;
use App\Models\Mongo\PdfParsingResult;
use App\Models\Mongo\SdgClassification;
use App\Models\PlatformSetting;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\Role;
use App\Models\User;
use App\Services\AI\OpenAiResearchMetadataExtractor;
use App\Services\AI\OpenAiSdgClassifier;
use App\Services\AI\PdfTextExtractionService;
use App\Services\AiPipelineResultWriter;
use App\Services\AiPipelineRunManager;
use App\Services\PlatformSettingsService;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config([
        'queue.default' => 'database',
        'rikms.ai_processing.trigger_per_user_minute' => 3,
        'rikms.ai_processing.trigger_per_agency_minute' => 10,
        'rikms.ai_processing.trigger_per_research_hour' => 6,
    ]);

    $settings = app(PlatformSettingsService::class);
    $definition = $settings->definition(PlatformSettingsService::AI_PROCESSING_ENABLED);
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
    $settings->forgetCache();
});

function asyncAiAgency(string $suffix): Agency
{
    return Agency::create([
        'slug' => 'async-ai-'.$suffix,
        'name' => 'Async AI '.str($suffix)->headline(),
        'short_name' => str($suffix)->upper()->limit(12, '')->toString(),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

function asyncAiAdmin(Agency $agency, string $suffix): User
{
    $role = Role::updateOrCreate(
        ['slug' => 'agency_admin'],
        ['name' => 'Agency Admin', 'display_name' => 'Agency Admin', 'is_system' => true, 'is_active' => true],
    );
    $user = User::factory()->create([
        'agency_id' => $agency->id,
        'email' => "async-ai-{$suffix}@example.test",
        'role' => 'agency_admin',
        'status' => 'active',
    ]);
    $user->roles()->syncWithoutDetaching([$role->id => ['assigned_at' => now()]]);

    return $user;
}

function asyncAiResearch(Agency $agency, User $admin, string $suffix): Research
{
    return Research::create([
        'slug' => 'async-ai-'.$suffix,
        'agency_id' => $agency->id,
        'uploaded_by' => $admin->id,
        'title' => 'Async AI '.$suffix,
        'abstract' => 'Async queue test.',
        'authors' => ['RIKMS Tester'],
        'publication_year' => 2026,
        'category' => 'Governance',
        'document_type' => 'research-study',
        'status' => 'draft',
        'access_level' => 'restricted',
    ]);
}

function asyncAiFile(Research $research, Agency $agency, User $admin, string $suffix): ResearchFile
{
    return ResearchFile::create([
        'research_id' => $research->id,
        'agency_id' => $agency->id,
        'uploaded_by' => $admin->id,
        'original_name' => $suffix.'.pdf',
        'stored_name' => $suffix.'.pdf',
        'disk' => 'local',
        'path' => 'async-ai/'.$suffix.'.pdf',
        'mime_type' => 'application/pdf',
        'extension' => 'pdf',
        'size_bytes' => 100,
        'checksum' => hash('sha256', $suffix),
        'file_type' => 'research_document',
        'visibility' => 'private',
        'access_level' => 'restricted',
        'status' => 'active',
        'uploaded_at' => now(),
    ]);
}

test('agency AI trigger returns 202 and queues the ordered chain without inline execution', function () {
    Queue::fake();
    $agency = asyncAiAgency('enqueue');
    $admin = asyncAiAdmin($agency, 'enqueue');
    $research = asyncAiResearch($agency, $admin, 'enqueue');
    $file = asyncAiFile($research, $agency, $admin, 'enqueue');

    $response = $this->actingAs($admin)
        ->postJson("/api/agency/research/{$research->id}/ai-results/process")
        ->assertAccepted()
        ->assertJsonPath('data.status', 'queued')
        ->assertJsonPath('data.queue', 'ai-processing')
        ->assertJsonPath('data.file_id', $file->id);

    $processingId = $response->json('data.processing_id');
    expect($processingId)->toBeString()->not->toBeEmpty();

    Queue::assertPushed(ParsePdfDocumentJob::class, function (ParsePdfDocumentJob $job) use ($file): bool {
        expect($job->fileChecksum)->toBe($file->checksum)
            ->and($job->queue)->toBe('ai-processing');
        $job->assertHasChain([
            ExtractResearchMetadataJob::class,
            ClassifyResearchSdgJob::class,
        ]);

        return true;
    });
    Queue::assertNotPushed(ExtractResearchMetadataJob::class);
    Queue::assertNotPushed(ClassifyResearchSdgJob::class);
});

test('the accepted request persists one root chain row on the database queue', function () {
    $agency = asyncAiAgency('database-queue');
    $admin = asyncAiAdmin($agency, 'database-queue');
    $research = asyncAiResearch($agency, $admin, 'database-queue');
    asyncAiFile($research, $agency, $admin, 'database-queue');

    $this->actingAs($admin)
        ->postJson("/api/agency/research/{$research->id}/ai-results/process")
        ->assertAccepted();

    $this->assertDatabaseCount('jobs', 1);
    $this->assertDatabaseHas('jobs', [
        'queue' => 'ai-processing',
        'attempts' => 0,
    ]);
});

test('duplicate trigger reuses the same current-file run and status is agency scoped', function () {
    Queue::fake();
    $agency = asyncAiAgency('reuse');
    $admin = asyncAiAdmin($agency, 'reuse');
    $research = asyncAiResearch($agency, $admin, 'reuse');
    asyncAiFile($research, $agency, $admin, 'reuse');

    $first = $this->actingAs($admin)->postJson("/api/agency/research/{$research->id}/ai-results/process")->assertAccepted();
    $second = $this->actingAs($admin)->postJson("/api/agency/research/{$research->id}/ai-results/process")
        ->assertAccepted()
        ->assertJsonPath('data.reused', true);

    expect($second->json('data.processing_id'))->toBe($first->json('data.processing_id'));
    Queue::assertPushed(ParsePdfDocumentJob::class, 1);

    $this->actingAs($admin)
        ->getJson("/api/agency/research/{$research->id}/ai-processing/{$first->json('data.processing_id')}")
        ->assertOk()
        ->assertJsonPath('data.status', 'queued');

    $otherAgency = asyncAiAgency('reuse-other');
    $otherAdmin = asyncAiAdmin($otherAgency, 'reuse-other');
    $this->actingAs($otherAdmin)
        ->getJson("/api/agency/research/{$research->id}/ai-processing/{$first->json('data.processing_id')}")
        ->assertForbidden();
});

test('an unavailable AI service refuses to queue work', function (bool $enabled, string $codePath, string $code) {
    Queue::fake();

    if ($enabled) {
        config(['queue.default' => 'sync']);
    } else {
        PlatformSetting::where('key', PlatformSettingsService::AI_PROCESSING_ENABLED)->update(['value' => 'false']);
        app(PlatformSettingsService::class)->forgetCache();
    }

    $agency = asyncAiAgency('unavailable');
    $admin = asyncAiAdmin($agency, 'unavailable');
    $research = asyncAiResearch($agency, $admin, 'unavailable');
    $file = asyncAiFile($research, $agency, $admin, 'unavailable');

    $this->actingAs($admin)
        ->postJson("/api/agency/research/{$research->id}/ai-results/process")
        ->assertServiceUnavailable()
        ->assertJsonPath($codePath, $code);

    expect(data_get($file->fresh()->metadata, 'ai_processing.run'))->toBeNull();
    Queue::assertNothingPushed();
})->with([
    'processing disabled' => [false, 'errors.code', 'AI_PROCESSING_DISABLED'],
    'asynchronous queue unavailable' => [true, 'errors.code.0', 'AI_QUEUE_UNAVAILABLE'],
]);

test('an aged queued AI run reports stalled without dispatching a duplicate', function () {
    Queue::fake();
    config(['rikms.ai_processing.stalled_after_seconds' => 300]);
    $agency = asyncAiAgency('stalled');
    $admin = asyncAiAdmin($agency, 'stalled');
    $research = asyncAiResearch($agency, $admin, 'stalled');
    asyncAiFile($research, $agency, $admin, 'stalled');
    $url = "/api/agency/research/{$research->id}";

    $run = $this->actingAs($admin)
        ->postJson("{$url}/ai-results/process")
        ->assertAccepted()
        ->assertJsonPath('data.status', 'queued')
        ->json('data.processing_id');

    $this->travel(6)->minutes();

    $this->getJson("{$url}/ai-processing/{$run}")
        ->assertOk()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.stages.pdf_parsing.reason', 'Processing has not reported progress within the expected window.');

    $this->postJson("{$url}/ai-results/process")
        ->assertAccepted()
        ->assertJsonPath('data.processing_id', $run)
        ->assertJsonPath('data.reused', true);

    Queue::assertPushed(ParsePdfDocumentJob::class, 1);
});

test('missing ambiguous and superseded authoritative PDFs are rejected before dispatch', function () {
    Queue::fake();
    $agency = asyncAiAgency('authority');
    $admin = asyncAiAdmin($agency, 'authority');

    $missing = asyncAiResearch($agency, $admin, 'missing');
    $this->actingAs($admin)
        ->postJson("/api/agency/research/{$missing->id}/ai-results/process")
        ->assertUnprocessable()
        ->assertJsonPath('errors.code.0', 'MAIN_PDF_NOT_FOUND');

    $ambiguous = asyncAiResearch($agency, $admin, 'ambiguous');
    asyncAiFile($ambiguous, $agency, $admin, 'ambiguous-a');
    asyncAiFile($ambiguous, $agency, $admin, 'ambiguous-b');
    $this->actingAs($admin)
        ->postJson("/api/agency/research/{$ambiguous->id}/ai-results/process")
        ->assertConflict()
        ->assertJsonPath('errors.code.0', 'AMBIGUOUS_MAIN_PDF');

    $superseded = asyncAiResearch($agency, $admin, 'superseded');
    asyncAiFile($superseded, $agency, $admin, 'superseded');
    $replacement = asyncAiResearch($agency, $admin, 'replacement');
    $superseded->forceFill(['superseded_by_id' => $replacement->id])->save();
    $this->actingAs($admin)
        ->postJson("/api/agency/research/{$superseded->id}/ai-results/process")
        ->assertUnprocessable()
        ->assertJsonPath('errors.code.0', 'STALE_RESEARCH_VERSION');

    Queue::assertNothingPushed();
});

test('AI trigger has a dedicated per-user rate limit', function () {
    Queue::fake();
    config(['rikms.ai_processing.trigger_per_user_minute' => 2]);
    $agency = asyncAiAgency('limit');
    $admin = asyncAiAdmin($agency, 'limit');
    $research = asyncAiResearch($agency, $admin, 'limit');
    asyncAiFile($research, $agency, $admin, 'limit');

    $this->actingAs($admin)->postJson("/api/agency/research/{$research->id}/ai-results/process")->assertAccepted();
    $this->actingAs($admin)->postJson("/api/agency/research/{$research->id}/ai-results/process")->assertAccepted();
    $this->actingAs($admin)
        ->postJson("/api/agency/research/{$research->id}/ai-results/process")
        ->assertTooManyRequests()
        ->assertJsonPath('errors.code.0', 'AI_PROCESSING_RATE_LIMITED');
});

test('a permanent metadata prerequisite failure marks the job failed so its chain cannot continue', function () {
    $writer = Mockery::mock(AiPipelineResultWriter::class);
    $writer->shouldReceive('latestExtractedPdfText')->once()->andReturn(null);
    $writer->shouldReceive('writeAiMetadataFailure')->once();
    $runs = Mockery::mock(AiPipelineRunManager::class);
    $runs->shouldReceive('startStage')->once();
    $runs->shouldReceive('failStage')->once();

    $job = (new ExtractResearchMetadataJob(10, 20, 30, 40, str_repeat('a', 64)))
        ->withFakeQueueInteractions();
    $job->handle($writer, Mockery::mock(OpenAiResearchMetadataExtractor::class), $runs);
    $job->assertFailedWith(PermanentAiPipelineException::class);

    expect($job->tries)->toBe(3)
        ->and($job->backoff)->toBe([10, 30, 60]);
});

test('a transient metadata provider failure bubbles for bounded queue retry', function () {
    $writer = Mockery::mock(AiPipelineResultWriter::class);
    $writer->shouldReceive('latestExtractedPdfText')->once()->andReturn('Extracted PDF text');
    $extractor = Mockery::mock(OpenAiResearchMetadataExtractor::class);
    $extractor->shouldReceive('extract')->once()->andThrow(new RuntimeException('temporary provider outage'));
    $runs = Mockery::mock(AiPipelineRunManager::class);
    $runs->shouldReceive('startStage')->once();
    $runs->shouldNotReceive('completeStage');
    $runs->shouldNotReceive('failStage');

    $job = new ExtractResearchMetadataJob(10, 20, 30, 40, str_repeat('b', 64));

    expect(fn () => $job->handle($writer, $extractor, $runs))
        ->toThrow(RuntimeException::class, 'temporary provider outage');
});

test('a stale authoritative file fails immediately without invoking a pipeline stage', function () {
    $writer = Mockery::mock(AiPipelineResultWriter::class);
    $writer->shouldNotReceive('latestExtractedPdfText');
    $runs = Mockery::mock(AiPipelineRunManager::class);
    $runs->shouldReceive('startStage')
        ->once()
        ->andThrow(new PermanentAiPipelineException('stale_file'));

    $job = (new ExtractResearchMetadataJob(10, 20, 30, 40, str_repeat('c', 64)))
        ->withFakeQueueInteractions();
    $job->handle($writer, Mockery::mock(OpenAiResearchMetadataExtractor::class), $runs);
    $job->assertFailedWith(PermanentAiPipelineException::class);
});

test('automatic PAR upload replacement and manual requests share one durable run', function () {
    Storage::fake('local');
    $agency = asyncAiAgency('par-run');
    $admin = asyncAiAdmin($agency, 'par-run');
    $research = asyncAiResearch($agency, $admin, 'par-run');
    $research->update(['document_type' => 'project-accomplishment']);
    $url = "/api/agency/research/{$research->id}";
    $this->actingAs($admin);

    $oldId = $this->postJson("{$url}/files", [
        'file' => testPdfUpload('par-queued.pdf', 16), 'file_type' => 'project-accomplishment',
        'expected_draft_version' => 0, 'upload_operation_id' => (string) str()->uuid(),
    ])->assertCreated()->assertJsonPath('data.draft_version', 1)->json('data.id');
    $oldFile = ResearchFile::findOrFail($oldId);
    $old = data_get($oldFile->metadata, 'ai_processing.run');
    expect($old['status'])->toBe('queued')->and($old['attempt_id'])->toBeString();
    $this->assertDatabaseCount('jobs', 1);
    $this->getJson("{$url}/ai-results")->assertOk()
        ->assertJsonPath('data.current_processing.processing_id', $old['id'])
        ->assertJsonPath('data.current_processing.status', 'queued')
        ->assertJsonMissingPath('data.current_processing.attempt_id');
    $this->postJson("{$url}/ai-results/process")->assertAccepted()->assertJsonPath('data.reused', true);
    $this->assertDatabaseCount('jobs', 1);

    $newId = $this->postJson("{$url}/par-main-pdf", [
        'file' => testPdfUpload('replacement.pdf', 17),
        'expected_draft_version' => 1, 'expected_main_file_id' => $oldId,
        'operation_id' => (string) str()->uuid(),
    ])->assertCreated()->assertJsonPath('data.draft_version', 2)->json('data.file.id');
    $new = data_get(ResearchFile::findOrFail($newId)->metadata, 'ai_processing.run');
    expect($new['id'])->not->toBe($old['id'])
        ->and(data_get($oldFile->fresh()->metadata, 'ai_processing.run.status'))->toBe('stale');
    $this->postJson("{$url}/ai-results/process")->assertAccepted()
        ->assertJsonPath('data.reused', true)->assertJsonPath('data.processing_id', $new['id']);
    $this->assertDatabaseCount('jobs', 2);
});

test('a PAR run stalls only without a durable queue job and fences a displaced attempt', function () {
    config(['rikms.ai_processing.stalled_after_seconds' => 300]);
    $agency = asyncAiAgency('par-stall');
    $admin = asyncAiAdmin($agency, 'par-stall');
    $research = asyncAiResearch($agency, $admin, 'par-stall');
    $research->update(['document_type' => 'project-accomplishment']);
    $file = asyncAiFile($research, $agency, $admin, 'par-stall');
    $file->update(['file_type' => 'project-accomplishment']);
    $url = "/api/agency/research/{$research->id}";
    $this->actingAs($admin);
    $logical = $this->postJson("{$url}/ai-results/process")->assertAccepted()->json('data.processing_id');
    $old = data_get($file->fresh()->metadata, 'ai_processing.run.attempt_id');
    $this->travel(10)->minutes();
    $this->getJson("{$url}/ai-processing/{$logical}")->assertOk()->assertJsonPath('data.status', 'queued');
    DB::table('jobs')->update(['reserved_at' => now()->timestamp]);
    $this->getJson("{$url}/ai-processing/{$logical}")->assertOk()->assertJsonPath('data.status', 'queued');
    DB::table('jobs')->delete();
    $this->getJson("{$url}/ai-processing/{$logical}")->assertOk()->assertJsonPath('data.status', 'stalled')->assertJsonPath('data.retryable', true);
    expect(data_get($file->fresh()->metadata, 'ai_processing.run.status'))->toBe('stalled');

    $this->postJson("{$url}/ai-results/process")->assertAccepted()
        ->assertJsonPath('data.processing_id', $logical)->assertJsonPath('data.reused', false);
    $new = data_get($file->fresh()->metadata, 'ai_processing.run');
    expect($new['attempt_id'])->not->toBe($old)->and($new['attempt_number'])->toBe(2);
    $runs = app(AiPipelineRunManager::class);
    expect(fn () => $runs->publish($file->id, $old, fn () => throw new LogicException('Publication must be fenced'), $file->checksum))
        ->toThrow(PermanentAiPipelineException::class, 'stale_attempt');
    expect(fn () => $runs->failStage($file->id, $file->checksum, 'ai_metadata', 'late failure', false, $old))
        ->toThrow(PermanentAiPipelineException::class, 'stale_attempt');
    $this->assertDatabaseCount('jobs', 1);
});

test('a PAR PDF stays committed when asynchronous AI dispatch is unavailable', function () {
    Storage::fake('local');
    config(['queue.default' => 'sync']);
    $agency = asyncAiAgency('par-queue-down');
    $admin = asyncAiAdmin($agency, 'par-queue-down');
    $research = asyncAiResearch($agency, $admin, 'par-queue-down');
    $research->update(['document_type' => 'project-accomplishment']);
    $url = "/api/agency/research/{$research->id}";
    $this->actingAs($admin)->postJson("{$url}/files", [
        'file' => testPdfUpload('par-queue-down.pdf', 16), 'file_type' => 'project-accomplishment',
        'expected_draft_version' => 0,
    ])->assertCreated()->assertJsonPath('data.draft_version', 1);

    $file = $research->files()->sole();
    Storage::disk('local')->assertExists($file->path);
    $this->assertDatabaseCount('jobs', 0);
    $this->getJson("{$url}/ai-results")->assertOk()
        ->assertJsonPath('data.current_processing.status', 'failed')
        ->assertJsonPath('data.current_processing.retryable', true);
    $this->assertDatabaseHas('audit_logs', ['event' => 'ai_processing.dispatch_failed', 'auditable_id' => $research->id]);
});

test('isolated PAR database worker respects the controlled prerequisite outcome', function (bool $succeeds) {
    if (DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'rikms_par4c_test'
        || config('database.connections.mongodb.database') !== 'rikms_7f2_test_ai') {
        $this->markTestSkipped('Verified disposable PAR MySQL and MongoDB services are required.');
    }

    Storage::fake('local');
    $agency = asyncAiAgency('par-worker');
    $admin = asyncAiAdmin($agency, 'par-worker');
    $research = asyncAiResearch($agency, $admin, 'par-worker');
    $research->update(['document_type' => 'project-accomplishment']);
    $url = "/api/agency/research/{$research->id}";
    $this->actingAs($admin);
    $fileId = $this->postJson("{$url}/files", [
        'file' => testPdfUpload('par-worker.pdf', 16), 'file_type' => 'project-accomplishment',
        'expected_draft_version' => 0,
    ])->assertCreated()->json('data.id');
    $models = [PdfParsingResult::class, AiMetadata::class, SdgClassification::class];
    foreach ($models as $model) {
        $model::query()->where('file_id', $fileId)->delete();
    }

    $this->mock(PdfTextExtractionService::class, fn ($mock) => $mock->shouldReceive('extract')->once()->andReturn([
        'success' => $succeeds, 'text' => $succeeds ? 'Controlled PDF accomplishment text.' : '', 'method' => 'test', 'page_count' => 1,
    ]));
    $this->mock(OpenAiResearchMetadataExtractor::class, fn ($mock) => $mock->shouldReceive('extract')->times((int) $succeeds)->andReturn(['title' => 'Controlled extracted title']));
    $this->mock(OpenAiSdgClassifier::class, fn ($mock) => $mock->shouldReceive('classify')->times((int) $succeeds)->andReturn(['overall_confidence' => 0.6]));

    try {
        if (! $succeeds) {
            app('queue.worker')->runNextJob('database', 'ai-processing', new WorkerOptions(sleep: 0));
            $this->assertDatabaseCount('jobs', 0);
            $this->getJson("{$url}/ai-results")->assertOk()
                ->assertJsonPath('data.current_processing.status', 'failed')
                ->assertJsonPath('data.metadata_evidence', null);
            expect(AiMetadata::where('file_id', $fileId)->exists())->toBeFalse();

            return;
        }

        foreach (['pdf_parsing', 'ai_metadata', 'sdg_classification'] as $stage) {
            $this->assertDatabaseCount('jobs', 1);
            app('queue.worker')->runNextJob('database', 'ai-processing', new WorkerOptions(sleep: 0));
            expect(data_get(ResearchFile::findOrFail($fileId)->metadata, "ai_processing.run.stages.{$stage}.status"))->toBe('completed');
        }
        $this->assertDatabaseCount('jobs', 0);
        $this->getJson("{$url}/ai-results")->assertOk()
            ->assertJsonPath('data.current_processing.status', 'completed')
            ->assertJsonPath('data.metadata_evidence.file_id', $fileId)
            ->assertJsonPath('data.ai_metadata.extracted_title', 'Controlled extracted title');
        $this->postJson("{$url}/ai-results/process")->assertAccepted()
            ->assertJsonPath('data.reused', true)->assertJsonPath('data.status', 'completed');
        $this->assertDatabaseCount('jobs', 0);
    } finally {
        foreach ($models as $model) {
            $model::query()->where('file_id', $fileId)->delete();
        }
    }
})->with(['complete chain' => [true], 'failed prerequisite' => [false]]);
