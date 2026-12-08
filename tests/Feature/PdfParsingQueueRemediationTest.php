<?php

use App\Jobs\ClassifyResearchSdgJob;
use App\Jobs\ExtractResearchMetadataJob;
use App\Jobs\ParsePdfDocumentJob;
use App\Models\Agency;
use App\Models\PlatformSetting;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\User;
use App\Services\AI\PdfTextExtractionService;
use App\Services\AiPipelineResultWriter;
use App\Services\PdfJobReconciliationService;
use App\Services\PlatformSettingsService;
use App\Services\QueueJobPayloadInspector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

function phase7d3Context(string $suffix, string $content = '%PDF-1.4 queue test %%EOF'): array
{
    Storage::fake('phase7d3');
    config()->set('filesystems.disks.phase7d3.driver', 'local');
    PlatformSetting::updateOrCreate(
        ['key' => PlatformSettingsService::AI_PROCESSING_ENABLED],
        ['value' => 'true', 'type' => 'boolean', 'group' => 'ai', 'label' => 'AI Processing Enabled'],
    );
    app(PlatformSettingsService::class)->forgetCache();
    $agency = Agency::create([
        'slug' => 'phase7d3-'.$suffix,
        'name' => 'Phase 7D3 '.$suffix,
        'short_name' => 'P7D3',
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
    $user = User::factory()->create(['agency_id' => $agency->id, 'status' => 'active']);
    $research = Research::create([
        'slug' => 'phase7d3-research-'.$suffix,
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'title' => 'Queue reconciliation '.$suffix,
        'status' => 'draft',
        'access_level' => 'restricted',
    ]);
    $path = 'research/'.$research->id.'/'.$suffix.'.pdf';
    Storage::disk('phase7d3')->put($path, $content);
    $file = ResearchFile::create([
        'research_id' => $research->id,
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'original_name' => $suffix.'.pdf',
        'stored_name' => $suffix.'.pdf',
        'disk' => 'phase7d3',
        'path' => $path,
        'mime_type' => 'application/pdf',
        'extension' => 'pdf',
        'size_bytes' => strlen($content),
        'checksum' => hash('sha256', $content),
        'file_type' => 'research_document',
        'status' => 'active',
        'metadata' => ['ai_processing' => ['pdf_parsing' => ['status' => 'queued']]],
        'uploaded_at' => now(),
    ]);

    return [$agency, $user, $research, $file, $content];
}

function phase7d3Payload(ParsePdfDocumentJob $job): string
{
    return json_encode([
        'displayName' => ParsePdfDocumentJob::class,
        'data' => [
            'commandName' => ParsePdfDocumentJob::class,
            'command' => serialize($job),
        ],
    ], JSON_THROW_ON_ERROR);
}

test('AI jobs restore the checksum default when loading an older queue payload', function (string $jobClass) {
    $checksum = hash('sha256', 'current-pdf');
    $job = new $jobClass(10, 20, 30, 40, fileChecksum: $checksum);
    $restored = unserialize(serialize($job), ['allowed_classes' => [$jobClass]]);
    expect($restored->fileChecksum)->toBe($checksum);

    unset($job->fileChecksum);
    $legacy = unserialize(serialize($job), ['allowed_classes' => [$jobClass]]);
    expect($legacy->fileChecksum)->toBeNull()
        ->and($legacy->fileId)->toBe(20)
        ->and($legacy->attemptId)->toBeNull();
})->with([ParsePdfDocumentJob::class, ExtractResearchMetadataJob::class, ClassifyResearchSdgJob::class]);

test('known queue payload scalars are inspected without object unserialization', function () {
    $job = new ParsePdfDocumentJob(10, 20, 30, 40);
    $payload = phase7d3Payload($job);
    $result = app(QueueJobPayloadInspector::class)->inspect($payload);

    expect($result)->toBe([
        'class' => ParsePdfDocumentJob::class,
        'research_id' => 10,
        'file_id' => 20,
        'agency_id' => 30,
        'uploaded_by_user_id' => 40,
    ]);
});

test('authoritative reconciliation rejects missing stale archived and cross-agency references', function () {
    [$agency, $user, $research, $file] = phase7d3Context('classify');
    $service = app(PdfJobReconciliationService::class);

    expect($service->assess($research->id, $file->id, $agency->id, $user->id, false)['classification'])
        ->toBe(PdfJobReconciliationService::READY_TO_PROCESS);

    Storage::disk('phase7d3')->delete($file->path);
    expect($service->assess($research->id, $file->id, $agency->id, $user->id, false)['classification'])
        ->toBe(PdfJobReconciliationService::SOURCE_FILE_MISSING);

    Storage::disk('phase7d3')->put($file->path, 'restored');
    expect($service->assess($research->id, $file->id, $agency->id + 1, $user->id, false)['classification'])
        ->toBe(PdfJobReconciliationService::INVALID_REFERENCE);

    $research->update(['status' => 'archived', 'archived_at' => now()]);
    expect($service->assess($research->id, $file->id, $agency->id, $user->id, false)['classification'])
        ->toBe(PdfJobReconciliationService::STALE_FILE_VERSION);
});

test('ambiguous active main pdfs and mysql-only completion require review', function () {
    [$agency, $user, $research, $first] = phase7d3Context('versions-one');
    $secondContent = '%PDF-1.4 newer %%EOF';
    $secondPath = 'research/'.$research->id.'/newer.pdf';
    Storage::disk('phase7d3')->put($secondPath, $secondContent);
    $second = $first->replicate()->forceFill([
        'path' => $secondPath,
        'stored_name' => 'newer.pdf',
        'size_bytes' => strlen($secondContent),
        'checksum' => hash('sha256', $secondContent),
        'uploaded_at' => now()->addSecond(),
    ]);
    $second->save();
    $service = app(PdfJobReconciliationService::class);

    expect($service->assess($research->id, $first->id, $agency->id, $user->id, false)['classification'])
        ->toBe(PdfJobReconciliationService::NEEDS_MANUAL_REVIEW);

    $metadata = $second->metadata;
    data_set($metadata, 'ai_processing.pdf_parsing.status', 'completed');
    $second->forceFill(['metadata' => $metadata])->save();

    expect($service->assess($research->id, $second->id, $agency->id, $user->id, false)['classification'])
        ->toBe(PdfJobReconciliationService::NEEDS_MANUAL_REVIEW);
});

test('duplicate delivery processes once and exact source bytes are not modified', function () {
    [$agency, $user, $research, $file, $content] = phase7d3Context('idempotent');
    config()->set('database.connections.mongodb.dsn', 'mongodb://isolated.test');
    $ready = ['classification' => PdfJobReconciliationService::READY_TO_PROCESS, 'reason' => 'ready', 'file' => $file];
    $done = ['classification' => PdfJobReconciliationService::ALREADY_COMPLETED, 'reason' => 'done', 'file' => $file];
    $reconciler = Mockery::mock(PdfJobReconciliationService::class);
    $reconciler->shouldReceive('assess')->twice()->andReturn($ready, $done);
    $extractor = Mockery::mock(PdfTextExtractionService::class);
    $extractor->shouldReceive('extract')->once()->andReturn([
        'success' => true,
        'text' => 'parsed',
        'method' => 'test',
        'error' => null,
        'page_count' => 1,
    ]);
    $writer = Mockery::mock(AiPipelineResultWriter::class);
    $writer->shouldReceive('mongodbConfigured')->twice()->andReturnTrue();
    $writer->shouldReceive('writePdfParsingResult')->once();
    $job = new ParsePdfDocumentJob($research->id, $file->id, $agency->id, $user->id);

    $job->handle($writer, $extractor, $reconciler);
    $job->handle($writer, $extractor, $reconciler);

    expect(Storage::disk('phase7d3')->get($file->path))->toBe($content)
        ->and($job->tries)->toBe(3)
        ->and($job->backoff)->toBe([10, 30, 60])
        ->and($job->uniqueId())->toBe('pdf-parsing:'.$file->id);
});

test('transient result-store failure bubbles for retry while permanent stale work is not parsed', function () {
    [$agency, $user, $research, $file] = phase7d3Context('retry');
    config()->set('database.connections.mongodb.dsn', 'mongodb://isolated.test');
    $ready = Mockery::mock(PdfJobReconciliationService::class);
    $ready->shouldReceive('assess')->once()->andReturn([
        'classification' => PdfJobReconciliationService::READY_TO_PROCESS,
        'reason' => 'ready',
        'file' => $file,
    ]);
    $extractor = Mockery::mock(PdfTextExtractionService::class);
    $extractor->shouldReceive('extract')->once()->andReturn([
        'success' => true,
        'text' => 'parsed',
        'method' => 'test',
        'error' => null,
        'page_count' => 1,
    ]);
    $writer = Mockery::mock(AiPipelineResultWriter::class);
    $writer->shouldReceive('mongodbConfigured')->once()->andReturnTrue();
    $writer->shouldReceive('writePdfParsingResult')->once()->andThrow(new RuntimeException('temporary result store outage'));

    expect(fn () => (new ParsePdfDocumentJob($research->id, $file->id, $agency->id, $user->id))
        ->handle($writer, $extractor, $ready))->toThrow(RuntimeException::class);

    $stale = Mockery::mock(PdfJobReconciliationService::class);
    $stale->shouldReceive('assess')->once()->andReturn([
        'classification' => PdfJobReconciliationService::STALE_FILE_VERSION,
        'reason' => 'stale',
        'file' => $file,
    ]);
    $staleExtractor = Mockery::mock(PdfTextExtractionService::class);
    $staleExtractor->shouldNotReceive('extract');
    $staleWriter = Mockery::mock(AiPipelineResultWriter::class);
    $staleWriter->shouldReceive('mongodbConfigured')->once()->andReturnTrue();

    (new ParsePdfDocumentJob($research->id, $file->id, $agency->id, $user->id))
        ->handle($staleWriter, $staleExtractor, $stale);
});

test('reconciliation command is dry run identity bound and execution gated', function () {
    $payload = phase7d3Payload(new ParsePdfDocumentJob(1, 2, 3, 4));
    DB::table('jobs')->insert([
        'queue' => 'default',
        'payload' => $payload,
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => now()->timestamp,
        'created_at' => now()->timestamp,
    ]);
    $service = Mockery::mock(PdfJobReconciliationService::class);
    $service->shouldReceive('assess')->andReturn([
        'classification' => PdfJobReconciliationService::READY_TO_PROCESS,
        'reason' => 'ready',
        'file' => null,
    ]);
    $this->app->instance(PdfJobReconciliationService::class, $service);
    $database = (string) DB::connection()->getDatabaseName();

    $this->artisan('rikms:pdf-jobs:reconcile', ['--expect-database' => 'wrong'])
        ->assertFailed();
    $this->artisan('rikms:pdf-jobs:reconcile', ['--expect-database' => $database])
        ->expectsOutputToContain('READY_TO_PROCESS')
        ->assertSuccessful();
    $this->artisan('rikms:pdf-jobs:reconcile', [
        '--expect-database' => $database,
        '--execute' => true,
        '--job' => [1],
        '--confirm' => 'PROCESS_VALIDATED_PDF_JOB',
    ])->assertFailed();

    expect(DB::table('jobs')->count())->toBe(1);
});
