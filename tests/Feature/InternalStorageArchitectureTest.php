<?php

use App\Jobs\ClassifyResearchSdgJob;
use App\Jobs\ExtractResearchMetadataJob;
use App\Jobs\ParsePdfDocumentJob;
use App\Models\Agency;
use App\Models\Mongo\AiMetadata;
use App\Models\PlatformSetting;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\User;
use App\Services\AiStatusReconciliationService;
use App\Services\PlatformSettingsService;
use App\Services\UploadQuotaService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

function internalStorageContext(): array
{
    $agency = Agency::create([
        'slug' => 'internal-storage-'.str()->random(8),
        'name' => 'Internal Storage Agency',
        'status' => 'active',
    ]);
    $user = User::factory()->create([
        'agency_id' => $agency->id,
        'role' => 'agency_admin',
        'status' => 'active',
    ]);
    $research = Research::create([
        'slug' => 'internal-storage-research-'.str()->random(8),
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'title' => 'Internal Storage Research',
        'status' => 'draft',
        'access_level' => 'restricted',
    ]);

    return [$agency, $user, $research];
}

test('agency quota counts each physical object once', function () {
    [$agency, $user, $research] = internalStorageContext();
    config()->set('rikms.uploads.agency_quota_mb', 1);

    foreach ([1, 2] as $index) {
        ResearchFile::create([
            'research_id' => $research->id,
            'agency_id' => $agency->id,
            'uploaded_by' => $user->id,
            'original_name' => "shared-{$index}.pdf",
            'stored_name' => 'shared.pdf',
            'disk' => 'local',
            'path' => 'research/shared.pdf',
            'size_bytes' => 700 * 1024,
            'status' => 'active',
        ]);
    }

    $quota = app(UploadQuotaService::class);

    expect($quota->usedBytes($agency->id))->toBe(700 * 1024)
        ->and($quota->canStore($agency->id, 400 * 1024))->toBeFalse();
});

test('storage reconciliation detects and repairs missing orphaned and stale objects', function () {
    Storage::fake('local');
    config()->set([
        'rikms.uploads.storage_disk' => 'local',
        'rikms.uploads.quarantine_disk' => 'local',
        'rikms.uploads.reconciliation_repair_enabled' => true,
    ]);
    [$agency, $user, $research] = internalStorageContext();
    $file = ResearchFile::create([
        'research_id' => $research->id,
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'original_name' => 'missing.pdf',
        'stored_name' => 'missing.pdf',
        'disk' => 'local',
        'path' => "research/{$research->id}/missing.pdf",
        'size_bytes' => 100,
        'status' => 'active',
    ]);
    Storage::disk('local')->put('research/orphan.pdf', 'orphan');
    Storage::disk('local')->put('research/quarantine/stale.pdf', 'stale');
    $this->travel(2)->hours();

    $this->artisan('rikms:storage-reconcile --repair --quarantine-hours=1')
        ->assertSuccessful();

    expect($file->refresh()->status)->toBe('missing');
    Storage::disk('local')->assertMissing('research/orphan.pdf');
    Storage::disk('local')->assertMissing('research/quarantine/stale.pdf');
});

test('storage repair preserves files referenced through a local disk alias', function () {
    $legacy = Storage::fake('local');
    $separate = Storage::fake('separate_uploads');
    config()->set([
        'filesystems.disks.private_uploads' => ['driver' => 'local', 'root' => $legacy->path('')],
        'rikms.uploads.storage_disk' => 'private_uploads',
        'rikms.uploads.quarantine_disk' => 'separate_uploads',
        'rikms.uploads.reconciliation_repair_enabled' => true,
    ]);
    [$agency, $user, $research] = internalStorageContext();

    foreach (['local' => 'retained.pdf', 'separate_uploads' => 'different-root.pdf'] as $disk => $name) {
        $path = "research/{$name}";
        Storage::disk($disk)->put($path, 'referenced object');
        ResearchFile::create([
            'research_id' => $research->id,
            'agency_id' => $agency->id,
            'uploaded_by' => $user->id,
            'original_name' => $name,
            'stored_name' => $name,
            'disk' => $disk,
            'path' => $path,
            'size_bytes' => 17,
            'status' => 'active',
        ]);
    }

    $permanent = Storage::disk('private_uploads');
    $permanent->put('research/different-root.pdf', 'unreferenced object');

    $this->artisan('rikms:storage-reconcile --repair')->assertSuccessful();

    $permanent->assertExists('research/retained.pdf');
    $permanent->assertMissing('research/different-root.pdf');
    $separate->assertExists('research/different-root.pdf');
});

test('AI status repair checks the whole file identity and preserves active runs', function () {
    [$agency, $user, $research] = internalStorageContext();
    $otherResearch = $research->replicate();
    $otherResearch->slug = $research->slug.'-other';
    $otherResearch->save();
    $checksum = hash('sha256', 'authoritative-pdf');
    $file = ResearchFile::create([
        'research_id' => $research->id,
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'original_name' => 'research.pdf',
        'stored_name' => 'research.pdf',
        'disk' => 'local',
        'path' => 'research/research.pdf',
        'checksum' => $checksum,
        'size_bytes' => 17,
        'status' => 'active',
        'metadata' => ['ai_processing' => ['ai_metadata' => ['status' => 'queued', 'source' => 'preserve-me']]],
    ]);
    $identity = [
        'file_id' => $file->id,
        'research_id' => $research->id,
        'agency_id' => $agency->id,
        'file_checksum' => $checksum,
        'processing_status' => 'completed',
    ];
    $service = app(AiStatusReconciliationService::class);

    $reconcile = fn (array $overrides, bool $repair = true) => $service->reconcile(
        new AiMetadata(array_replace($identity, $overrides)),
        'ai_metadata',
        $repair,
    );

    expect($reconcile(['file_id' => $file->id + 1000]))->toBe(['orphaned_ai_results', false])
        ->and($reconcile(['research_id' => $otherResearch->id]))->toBe(['ai_identity_conflicts', false])
        ->and($reconcile(['agency_id' => $agency->id + 1000]))->toBe(['ai_identity_conflicts', false])
        ->and($reconcile(['file_checksum' => null]))->toBe(['ai_checksum_conflicts', false])
        ->and($reconcile(['file_checksum' => hash('sha256', 'older-version')]))->toBe(['ai_checksum_conflicts', false])
        ->and($reconcile([], false))->toBe(['ai_status_mismatches', false])
        ->and(data_get($file->refresh()->metadata, 'ai_processing.ai_metadata.status'))->toBe('queued');

    $metadata = $file->metadata;
    data_set($metadata, 'ai_processing.run.status', 'processing');
    $file->update(['metadata' => $metadata]);

    expect($reconcile([]))->toBe(['ai_status_mismatches', false])
        ->and(data_get($file->refresh()->metadata, 'ai_processing.ai_metadata.status'))->toBe('queued');

    data_set($metadata, 'ai_processing.run.status', 'failed');
    $file->update(['metadata' => $metadata]);

    expect($reconcile([]))->toBe(['ai_status_mismatches', true])
        ->and(data_get($file->refresh()->metadata, 'ai_processing.ai_metadata.status'))->toBe('completed')
        ->and(data_get($file->metadata, 'ai_processing.ai_metadata.source'))->toBe('preserve-me')
        ->and($reconcile([]))->toBe([null, false]);
});

test('a stored active file can safely requeue its AI pipeline', function () {
    Storage::fake('local');
    Bus::fake();
    config()->set('rikms.uploads.storage_disk', 'local');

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

    [$agency, $user, $research] = internalStorageContext();
    $path = "research/{$research->id}/requeue.pdf";
    Storage::disk('local')->put($path, '%PDF-1.4');
    $file = ResearchFile::create([
        'research_id' => $research->id,
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'original_name' => 'requeue.pdf',
        'stored_name' => 'requeue.pdf',
        'disk' => 'local',
        'path' => $path,
        'size_bytes' => 8,
        'status' => 'active',
    ]);

    $this->artisan("rikms:ai-requeue {$file->id}")
        ->expectsOutput("AI processing requeued for research file {$file->id}.")
        ->assertSuccessful();

    Bus::assertChained([
        new ParsePdfDocumentJob($research->id, $file->id, $agency->id, $user->id),
        new ExtractResearchMetadataJob($research->id, $file->id, $agency->id, $user->id),
        new ClassifyResearchSdgJob($research->id, $file->id, $agency->id, $user->id),
    ]);

    expect(data_get($file->refresh()->metadata, 'ai_processing.pdf_parsing.status'))->toBe('queued')
        ->and(data_get($file->metadata, 'ai_processing.ai_metadata.status'))->toBe('queued')
        ->and(data_get($file->metadata, 'ai_processing.sdg_classification.status'))->toBe('queued');
});
