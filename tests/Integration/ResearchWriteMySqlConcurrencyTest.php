<?php

use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Mongo\AiMetadata;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\ResearchReportHighlight;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

test('draft revision duplicate quota and supporting limits are concurrency safe on mysql', function () {
    if (DB::connection()->getDriverName() !== 'mysql') {
        $this->markTestSkipped('Requires the isolated MySQL integration database for genuine row-lock concurrency.');
    }

    expect((string) DB::connection()->getDatabaseName())->toMatch('/(?:^|_)test(?:_|$)/i');
    $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);

    [, $createUser] = phase2ConcurrencyContext('par-create', 'draft');
    $key = (string) Str::uuid();
    $creates = phase2RunPair('create_par', $createUser, [
        ['title' => 'Concurrent PAR create', 'key' => $key],
        ['title' => 'Concurrent PAR create', 'key' => $key],
    ]);
    $createdId = $creates->first()['research_id'];
    expect($creates->pluck('http_status')->sort()->values()->all())->toBe([200, 201])
        ->and($creates->pluck('research_id')->unique()->count())->toBe(1)
        ->and(Research::where('uploaded_by', $createUser->id)->where('document_type', 'project-accomplishment')->count())->toBe(1)
        ->and(AuditLog::where('event', 'research.created')->where('auditable_id', $createdId)->count())->toBe(1);

    $par = Research::findOrFail($createdId);
    $seed = phase2RunPair('commit_main', $createUser, [
        [...phase2UploadPayload($par, 'seed-a', hash('sha256', 'old-pdf'), 10000), 'file_type' => 'project-accomplishment', 'expected_draft_version' => 1],
        [...phase2UploadPayload($par, 'seed-b', hash('sha256', 'old-pdf'), 10000), 'file_type' => 'project-accomplishment', 'expected_draft_version' => 1],
    ]);
    $old = $par->files()->where('status', 'active')->sole();
    $version = (int) ($par->reportDetail()->first()?->draft_version ?? 0);
    $replacements = phase2RunPair('replace_par_pdf', $createUser, array_map(
        fn (string $suffix) => [
            ...phase2UploadPayload($par, $suffix, hash('sha256', $suffix), 10000),
            'version' => $version, 'old_file_id' => $old->id, 'replacement_operation_id' => (string) Str::uuid(),
        ],
        ['replacement-a', 'replacement-b'],
    ));
    expect($seed->pluck('outcome')->sort()->values()->all())->toBe(['rejected', 'success'])
        ->and($replacements->pluck('outcome')->sort()->values()->all())->toBe(['rejected', 'success'], json_encode($replacements->all()))
        ->and($replacements->firstWhere('outcome', 'rejected')['http_status'])->toBe(409)
        ->and($par->reportDetail()->first()->draft_version)->toBe($version + 1)
        ->and($old->fresh()->status)->toBe('superseded')
        ->and($par->files()->where('status', 'active')->count())->toBe(1);

    [$draftAgency, $draftUser, $draft] = phase2ConcurrencyContext('draft', 'draft');
    $draft->update(['category' => 'Terminal Report']);
    $draft->reportDetail()->create(['draft_version' => 0]);
    $draftTrigger = 'phase2_draft_concurrency_delay';

    try {
        DB::unprepared("DROP TRIGGER IF EXISTS {$draftTrigger}");
        DB::unprepared("CREATE TRIGGER {$draftTrigger} BEFORE UPDATE ON research FOR EACH ROW DO SLEEP(1)");
        $draftResults = phase2RunPair('draft_save', $draftUser, [
            ['research_id' => $draft->id, 'title' => 'Concurrent Draft A', 'expected_draft_version' => 0],
            ['research_id' => $draft->id, 'title' => 'Concurrent Draft B', 'expected_draft_version' => 0],
        ]);
    } finally {
        DB::unprepared("DROP TRIGGER IF EXISTS {$draftTrigger}");
    }

    expect($draftResults->pluck('http_status')->sort()->values()->all())->toBe([200, 409])
        ->and($draft->fresh()->title)->toBeIn(['Concurrent Draft A', 'Concurrent Draft B'])
        ->and($draft->fresh()->reportDetail->draft_version)->toBe(1);

    [, $revisionUser, $published] = phase2ConcurrencyContext('revision', 'published');
    $revisionResults = phase2RunPair('create_revision', $revisionUser, [
        ['research_id' => $published->id],
        ['research_id' => $published->id],
    ]);

    expect($revisionResults->pluck('http_status')->sort()->values()->all())->toBe([200, 201])
        ->and($revisionResults->pluck('research_id')->unique()->count())->toBe(1)
        ->and(Research::query()->where('active_revision_parent_id', $published->id)->count())->toBe(1);

    [, $duplicateUser, $duplicateResearch] = phase2ConcurrencyContext('duplicate', 'draft');
    $duplicateChecksum = hash('sha256', 'same-concurrent-upload');
    $duplicateResults = phase2RunPair('commit_main', $duplicateUser, [
        phase2UploadPayload($duplicateResearch, 'duplicate-a', $duplicateChecksum, 10_000),
        phase2UploadPayload($duplicateResearch, 'duplicate-b', $duplicateChecksum, 10_000),
    ]);

    expect($duplicateResults->pluck('outcome')->sort()->values()->all())->toBe(['rejected', 'success'])
        ->and(ResearchFile::query()->where('research_id', $duplicateResearch->id)->count())->toBe(1);

    [, $mainUser, $mainResearch] = phase2ConcurrencyContext('main-file', 'draft');
    $mainResearch->update(['category' => 'Terminal Report']);
    $mainResults = phase2RunPair('commit_main', $mainUser, [
        array_merge(phase2UploadPayload($mainResearch, 'main-a', hash('sha256', 'main-a'), 10_000), ['file_type' => 'terminal-report']),
        array_merge(phase2UploadPayload($mainResearch, 'main-b', hash('sha256', 'main-b'), 10_000), ['file_type' => 'terminal-report']),
    ]);

    expect($mainResults->pluck('outcome')->sort()->values()->all())->toBe(['rejected', 'success'])
        ->and(ResearchFile::query()
            ->where('research_id', $mainResearch->id)
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->count())->toBe(1);

    [$quotaAgency, $quotaUser, $quotaResearch] = phase2ConcurrencyContext('quota', 'draft');
    config()->set('rikms.uploads.agency_quota_mb', 1);
    ResearchFile::create(array_merge(
        phase2StoredFileAttributes($quotaResearch, 'quota-existing', hash('sha256', 'quota-existing'), 1_000_000),
        ['uploaded_by' => $quotaUser->id, 'file_type' => 'policy_brief'],
    ));
    $quotaResults = phase2RunPair('commit_main', $quotaUser, [
        phase2UploadPayload($quotaResearch, 'quota-a', hash('sha256', 'quota-a'), 30_000, 1),
        phase2UploadPayload($quotaResearch, 'quota-b', hash('sha256', 'quota-b'), 30_000, 1),
    ]);

    expect($quotaResults->pluck('outcome')->sort()->values()->all())->toBe(['rejected', 'success'])
        ->and((int) ResearchFile::query()->where('agency_id', $quotaAgency->id)->sum('size_bytes'))->toBe(1_030_000);

    [, $supportUser, $supportResearch] = phase2ConcurrencyContext('support', 'draft');
    $highlight = ResearchReportHighlight::create([
        'research_id' => $supportResearch->id,
        'title' => 'Concurrent supporting files',
        'description' => 'Supporting-file count concurrency verification.',
        'sort_order' => 0,
    ]);

    foreach (range(1, 4) as $index) {
        ResearchFile::create(array_merge(
            phase2StoredFileAttributes($supportResearch, "support-existing-{$index}", hash('sha256', "support-existing-{$index}"), 1_000),
            [
                'uploaded_by' => $supportUser->id,
                'report_highlight_id' => $highlight->id,
                'file_type' => 'report-highlight-supporting',
            ],
        ));
    }

    $supportResults = phase2RunPair('commit_supporting', $supportUser, [
        array_merge(phase2UploadPayload($supportResearch, 'support-a', hash('sha256', 'support-a'), 1_000), [
            'highlight_id' => $highlight->id,
            'maximum_files' => 5,
        ]),
        array_merge(phase2UploadPayload($supportResearch, 'support-b', hash('sha256', 'support-b'), 1_000), [
            'highlight_id' => $highlight->id,
            'maximum_files' => 5,
        ]),
    ]);

    expect($supportResults->pluck('outcome')->sort()->values()->all())->toBe(['rejected', 'success'])
        ->and(ResearchFile::query()
            ->where('report_highlight_id', $highlight->id)
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->count())->toBe(5);

    [, $raceUser, $raceResearch] = phase2ConcurrencyContext('submit-race', 'draft');
    $raceResearch->update([
        'category' => 'Terminal Report',
        'sdgs' => ['SDG 9'],
    ]);
    $raceResearch->reportDetail()->create([
        'reporting_period' => 'Final',
        'project_start_date' => '2026-01-01',
        'project_end_date' => '2026-12-31',
        'allotted_budget' => 1000,
        'released_amount' => 1000,
        'obligated_amount' => 900,
        'utilized_amount' => 800,
        'physical_accomplishment_percent' => 100,
        'financial_as_of_date' => '2026-12-31',
        'pap_categories' => ['Research and Development'],
        'pap_description' => 'Complete classification.',
        'beneficiary_sectors' => ['government'],
        'draft_version' => 0,
    ]);
    $raceResearch->performanceItems()->create([
        'project_name' => 'Complete output',
        'target_numeric_value' => 10,
        'actual_numeric_value' => 10,
        'accomplishment_percentage' => 100,
        'project_status' => 'completed',
    ]);
    $raceResearch->reportHighlights()->create([
        'title' => 'Complete highlight',
        'description' => 'A complete highlight with enough detail for atomic submission validation.',
    ]);
    ResearchFile::create(array_merge(
        phase2StoredFileAttributes($raceResearch, 'submit-race-main', hash('sha256', 'submit-race-main'), 10_000),
        ['uploaded_by' => $raceUser->id, 'file_type' => 'terminal-report'],
    ));

    $raceResults = phase2RunPair('mixed', $raceUser, [
        [
            'operation' => 'draft_save',
            'research_id' => $raceResearch->id,
            'title' => 'Concurrent draft update',
            'expected_draft_version' => 0,
        ],
        [
            'operation' => 'submit',
            'research_id' => $raceResearch->id,
            'expected_draft_version' => 0,
        ],
    ]);
    $raceStatuses = $raceResults->pluck('http_status')->sort()->values()->all();

    expect($raceStatuses === [200, 403] || $raceStatuses === [200, 409])->toBeTrue()
        ->and($raceResearch->fresh()->status)->toBeIn(['draft', 'submitted']);

    [, $parUser, $parRace] = phase2ConcurrencyContext('par-submit-race', 'draft');
    $parRace->update(['document_type' => 'project-accomplishment', 'sdgs' => ['SDG 9']]);
    $parRace->reportDetail()->create([...$raceResearch->reportDetail()->sole()->getAttributes(), 'research_id' => $parRace->id, 'reporting_period' => 'Q2', 'draft_version' => 0]);
    $parRace->performanceItems()->create([...$raceResearch->performanceItems()->sole()->getAttributes(), 'research_id' => $parRace->id]);
    $parRace->reportHighlights()->create([...$raceResearch->reportHighlights()->sole()->getAttributes(), 'research_id' => $parRace->id]);
    $old = ResearchFile::create([
        ...phase2StoredFileAttributes($parRace, 'par-submit-main', hash('sha256', 'par-submit-main'), 10_000),
        'uploaded_by' => $parUser->id, 'file_type' => 'project-accomplishment',
    ]);

    $results = phase2RunPair('mixed', $parUser, [
        [
            ...phase2UploadPayload($parRace, 'submit-race-replacement', hash('sha256', 'submit-race-replacement'), 10_000),
            'operation' => 'replace_par_pdf', 'file_type' => 'project-accomplishment', 'version' => 0,
            'old_file_id' => $old->id, 'replacement_operation_id' => (string) Str::uuid(),
        ],
        ['operation' => 'submit', 'research_id' => $parRace->id, 'expected_draft_version' => 0],
    ]);
    $submitted = $results[1]['http_status'] === 200;
    expect($results->where('outcome', 'success')->count())->toBe(1)
        ->and($old->fresh()->status)->toBe($submitted ? 'active' : 'superseded')
        ->and($parRace->fresh()->status)->toBe($submitted ? 'submitted' : 'draft')
        ->and(AuditLog::where('auditable_id', $parRace->id)->where('event', 'research.submitted')->count())->toBe($submitted ? 1 : 0);
});

/** @return array{Agency, User, Research} */
function phase2ConcurrencyContext(string $suffix, string $status): array
{
    $agency = Agency::create([
        'slug' => "phase2-concurrency-{$suffix}",
        'name' => "Phase 2 Concurrency {$suffix}",
        'short_name' => 'P2'.mb_strtoupper(mb_substr($suffix, 0, 6)),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
    $user = User::factory()->create([
        'agency_id' => $agency->id,
        'role' => 'agency_admin',
        'status' => 'active',
    ]);
    $research = Research::create([
        'slug' => "phase2-concurrency-{$suffix}-research",
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'title' => "Phase 2 {$suffix} research",
        'abstract' => 'Independent-process Phase 2 concurrency verification.',
        'authors' => ['Concurrency Tester'],
        'publication_year' => 2026,
        'category' => 'Public Governance',
        'status' => $status,
        'access_level' => 'restricted',
        'published_at' => $status === 'published' ? now() : null,
    ]);

    return [$agency, $user, $research];
}

function phase2UploadPayload(Research $research, string $name, string $checksum, int $size, int $quotaMb = 10240): array
{
    return [
        'research_id' => $research->id,
        'original_name' => "{$name}.pdf",
        'stored_name' => "{$name}.pdf",
        'path' => "research/testing/{$name}.pdf",
        'checksum' => $checksum,
        'size_bytes' => $size,
        'quota_mb' => $quotaMb,
    ];
}

function phase2StoredFileAttributes(Research $research, string $name, string $checksum, int $size): array
{
    return [
        'research_id' => $research->id,
        'agency_id' => $research->agency_id,
        'original_name' => "{$name}.pdf",
        'stored_name' => "{$name}.pdf",
        'disk' => 'local',
        'path' => "research/testing/{$name}.pdf",
        'mime_type' => 'application/pdf',
        'extension' => 'pdf',
        'size_bytes' => $size,
        'checksum' => $checksum,
        'file_type' => 'research_document',
        'visibility' => 'private',
        'access_level' => 'restricted',
        'status' => 'active',
        'uploaded_at' => now(),
    ];
}

test('PAR metadata and accepted AI application serialize on the same draft token', function () {
    if (DB::connection()->getDriverName() !== 'mysql'
        || config('database.connections.mongodb.database') !== 'rikms_7f2_test_ai') {
        $this->markTestSkipped('Requires disposable MySQL and MongoDB for PAR metadata concurrency.');
    }
    $this->artisan('migrate', ['--force' => true])->assertExitCode(0);

    [, $user, $report] = phase2ConcurrencyContext('par-metadata', 'draft');
    $report->update(['document_type' => 'project-accomplishment']);
    $report->reportDetail()->create(['draft_version' => 4]);
    phase2RunPair('commit_main', $user, [
        [...phase2UploadPayload($report, 'metadata', hash('sha256', 'par-metadata'), 10000), 'file_type' => 'project-accomplishment', 'expected_draft_version' => 4],
    ]);
    $file = $report->files()->sole();
    $version = (int) $report->reportDetail()->value('draft_version');
    $result = AiMetadata::create([
        'idempotency_key' => (string) Str::uuid(),
        'research_id' => $report->id,
        'file_id' => $file->id,
        'file_checksum' => $file->checksum,
        'agency_id' => $report->agency_id,
        'title' => 'Accepted AI title',
        'processing_status' => 'completed',
        'review_status' => 'accepted',
        'reviewed_at' => now(),
        'reviewed_by' => $user->id,
    ]);

    $base = ['research_id' => $report->id, 'expected_draft_version' => $version];
    try {
        $manual = phase2RunPair('draft_save', $user, [
            [...$base, 'title' => 'Manual A', 'metadata_only' => true],
            [...$base, 'title' => 'Manual B', 'metadata_only' => true],
        ]);
        expect($manual->pluck('http_status')->sort()->values()->all())->toBe([200, 409])
            ->and((int) $report->reportDetail()->value('draft_version'))->toBe($version + 1);

        $base['expected_draft_version'] = $version + 1;
        $mixed = phase2RunPair('draft_save', $user, [
            [...$base, 'title' => 'Concurrent manual title', 'metadata_only' => true],
            [...$base, 'operation' => 'apply_ai', 'result_id' => (string) $result->getKey()],
        ]);
        expect($mixed->pluck('http_status')->sort()->values()->all())->toBe([200, 409])
            ->and((int) $report->reportDetail()->value('draft_version'))->toBe($version + 2)
            ->and($report->fresh()->title)->toBe($mixed[0]['http_status'] === 200 ? 'Concurrent manual title' : 'Accepted AI title')
            ->and(AuditLog::where('auditable_id', $report->id)->whereIn('event', ['research.updated', 'ai_result.applied'])->count())->toBe(2);

        $base['expected_draft_version'] = $version + 2;
        $children = phase2RunPair('draft_save', $user, [
            [...$base, 'patch' => ['par_corrective_actions' => [['description' => 'One action', 'owner' => 'Team A']]], 'metadata_only' => true],
            [...$base, 'patch' => ['par_corrective_actions' => [['description' => 'Other action', 'owner' => 'Team B']]], 'metadata_only' => true],
        ]);
        expect($children->pluck('http_status')->sort()->values()->all())->toBe([200, 409])
            ->and((int) $report->reportDetail()->value('draft_version'))->toBe($version + 3)
            ->and($report->parCorrectiveActions()->count())->toBe(1);

        $runResults = phase2RunPair('start_par_ai', $user, [
            ['research_id' => $report->id, 'file_id' => $file->id],
            ['research_id' => $report->id],
        ]);
        expect($runResults->pluck('processing_id')->unique()->count())->toBe(1)
            ->and($runResults->pluck('reused')->sort()->values()->all())->toBe([false, true])
            ->and(DB::table('jobs')->where('queue', 'ai-processing')->count())->toBe(1);
    } finally {
        $result->delete();
    }
});

function phase2RunPair(string $operation, User $user, array $payloads)
{
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rikms-phase2-'.Str::uuid();
    mkdir($directory, 0700, true);
    $goPath = $directory.DIRECTORY_SEPARATOR.'go';
    $processes = [];

    try {
        foreach ($payloads as $index => $payload) {
            $readyPath = $directory.DIRECTORY_SEPARATOR."ready-{$index}";
            $resultPath = $directory.DIRECTORY_SEPARATOR."result-{$index}.json";
            $workerOperation = $payload['operation'] ?? $operation;
            $process = new Process([
                PHP_BINARY,
                base_path('tests/Support/run_research_write_operation.php'),
                $workerOperation,
                base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)),
                (string) $user->id,
                $readyPath,
                $goPath,
                $resultPath,
            ], base_path(), timeout: 40);
            $process->start();
            $processes[] = compact('process', 'readyPath', 'resultPath');
        }

        $deadline = microtime(true) + 15;

        while (! collect($processes)->every(fn (array $item): bool => file_exists($item['readyPath']))) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Concurrent Phase 2 workers did not reach the start barrier.');
            }

            usleep(10_000);
            clearstatcache();
        }

        file_put_contents($goPath, 'go');

        foreach ($processes as $item) {
            $item['process']->wait();

            if (! $item['process']->isSuccessful()) {
                throw new RuntimeException($item['process']->getErrorOutput());
            }
        }

        $results = collect($processes)->map(
            fn (array $item): array => json_decode(file_get_contents($item['resultPath']), true, flags: JSON_THROW_ON_ERROR),
        );

        if ($results->contains(fn (array $result): bool => $result['outcome'] === 'error')) {
            throw new RuntimeException('Concurrent Phase 2 worker failed: '.json_encode($results->all(), JSON_THROW_ON_ERROR));
        }

        return $results;
    } finally {
        foreach ($processes as $item) {
            if ($item['process']->isRunning()) {
                $item['process']->stop();
            }
        }

        foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            unlink($path);
        }

        rmdir($directory);
    }
}
