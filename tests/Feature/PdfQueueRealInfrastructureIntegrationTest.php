<?php

use App\Jobs\ParsePdfDocumentJob;
use App\Models\Agency;
use App\Models\Mongo\AiMetadata;
use App\Models\Mongo\PdfParsingResult;
use App\Models\PlatformSetting;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\User;
use App\Services\AI\PdfTextExtractionService;
use App\Services\AiPipelineResultWriter;
use App\Services\MongoIndexReadinessService;
use App\Services\PlatformSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

test('isolated mysql queue and mongodb results remain idempotent and preserve reviewed metadata', function () {
    if (env('RIKMS_PDF_QUEUE_INTEGRATION') !== '1') {
        $this->markTestSkipped('Disposable MySQL and MongoDB integration services are not configured.');
    }

    expect(DB::connection()->getDriverName())->toBe('mysql')
        ->and((string) DB::connection()->getDatabaseName())->toStartWith('rikms_pdf_queue_test_');

    $indexes = app(MongoIndexReadinessService::class)->inspect(true);
    expect($indexes['ready'])->toBeTrue();

    Storage::fake('pdf-queue-integration');
    config()->set('filesystems.disks.pdf-queue-integration.driver', 'local');
    PlatformSetting::updateOrCreate(
        ['key' => PlatformSettingsService::AI_PROCESSING_ENABLED],
        ['value' => 'true', 'type' => 'boolean', 'group' => 'ai', 'label' => 'AI Processing Enabled'],
    );
    app(PlatformSettingsService::class)->forgetCache();

    $agency = Agency::create([
        'slug' => 'pdf-queue-integration',
        'name' => 'PDF Queue Integration',
        'short_name' => 'PQI',
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
    $user = User::factory()->create(['agency_id' => $agency->id, 'status' => 'active']);
    $research = Research::create([
        'slug' => 'pdf-queue-integration',
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'title' => 'PDF Queue Integration',
        'status' => 'draft',
        'access_level' => 'restricted',
    ]);
    $content = '%PDF-1.4 isolated integration %%EOF';
    $path = 'research/'.$research->id.'/integration.pdf';
    Storage::disk('pdf-queue-integration')->put($path, $content);
    $file = ResearchFile::create([
        'research_id' => $research->id,
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'original_name' => 'integration.pdf',
        'stored_name' => 'integration.pdf',
        'disk' => 'pdf-queue-integration',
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

    $extractor = Mockery::mock(PdfTextExtractionService::class);
    $extractor->shouldReceive('extract')->once()->andReturn([
        'success' => true,
        'text' => 'Idempotent extracted text.',
        'method' => 'integration-test',
        'error' => null,
        'page_count' => 1,
    ]);
    $writer = app(AiPipelineResultWriter::class);
    $job = new ParsePdfDocumentJob($research->id, $file->id, $agency->id, $user->id);
    $job->handle($writer, $extractor);
    $job->handle($writer, $extractor);

    expect(PdfParsingResult::query()->where('file_id', $file->id)->count())->toBe(1)
        ->and(PdfParsingResult::query()->where('file_id', $file->id)->firstOrFail()->processing_status)->toBe('completed');

    $writer->writePdfParsingResult($research->id, $file->id, $agency->id, $user->id, [
        'success' => false,
        'text' => '',
        'method' => 'integration-test',
        'error' => 'A late duplicate failure must not replace completion.',
        'page_count' => null,
    ]);

    expect(PdfParsingResult::query()->where('file_id', $file->id)->count())->toBe(1)
        ->and(PdfParsingResult::query()->where('file_id', $file->id)->firstOrFail()->processing_status)->toBe('completed');

    AiMetadata::query()->create([
        'idempotency_key' => 'ai_metadata:'.$file->id,
        'research_id' => $research->id,
        'file_id' => $file->id,
        'agency_id' => $agency->id,
        'title' => 'Approved title',
        'review_status' => 'accepted',
        'reviewed_at' => now(),
        'processing_status' => 'completed',
    ]);
    $writer->writeAiMetadataResult($research->id, $file->id, $agency->id, $user->id, [
        'title' => 'Retry-generated title',
        'authors' => [],
        'keywords' => [],
    ]);

    expect(AiMetadata::query()->where('file_id', $file->id)->count())->toBe(1)
        ->and(AiMetadata::query()->where('file_id', $file->id)->firstOrFail()->title)->toBe('Approved title')
        ->and(Storage::disk('pdf-queue-integration')->get($path))->toBe($content);
});
