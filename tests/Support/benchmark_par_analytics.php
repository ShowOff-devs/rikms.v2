<?php

use App\Services\Analytics\ProjectReportAnalyticsService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$expectedDatabase = getenv('RIKMS_ANALYTICS_BENCHMARK_DB') ?: '';
$identity = DB::selectOne('select database() as selected_database, current_user() as user_identity, @@hostname as server_hostname, @@port as server_port, version() as server_version');

if (! app()->environment('testing')
    || DB::connection()->getDriverName() !== 'mysql'
    || $expectedDatabase === ''
    || $identity->selected_database !== $expectedDatabase
    || ! str_contains($expectedDatabase, 'test')) {
    throw new RuntimeException('Refusing to benchmark outside the explicitly identified isolated MySQL test schema.');
}

$now = now();
$measureExisting = in_array('--measure-existing', $argv, true);
if ($measureExisting) {
    $agencyId = (int) DB::table('agencies')->where('slug', 'phase7b1-benchmark')->value('id');
    $userId = (int) DB::table('users')->where('email', 'phase7b1-benchmark@example.test')->value('id');
    if ($agencyId < 1 || $userId < 1) {
        throw new RuntimeException('Existing benchmark fixtures were not found.');
    }
} else {
    $agencyId = DB::table('agencies')->insertGetId([
        'slug' => 'phase7b1-benchmark',
        'name' => 'Phase 7B.1 Benchmark Agency',
        'short_name' => 'P7B1',
        'status' => 'active',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $userId = DB::table('users')->insertGetId([
        'agency_id' => $agencyId,
        'name' => 'Benchmark User',
        'email' => 'phase7b1-benchmark@example.test',
        'password' => bcrypt('benchmark-only'),
        'role' => 'agency_admin',
        'status' => 'active',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
}

function appendReports(int $from, int $to, int $agencyId, int $userId, mixed $now): void
{
    foreach (array_chunk(range($from, $to), 500) as $sequences) {
        DB::table('projects')->insert(array_map(fn (int $sequence): array => [
            'agency_id' => $agencyId,
            'project_code' => sprintf('BENCH-%05d', $sequence),
            'title' => sprintf('Benchmark Project %05d', $sequence),
            'created_at' => $now,
            'updated_at' => $now,
        ], $sequences));

        $projects = DB::table('projects')
            ->whereIn('project_code', array_map(fn (int $sequence): string => sprintf('BENCH-%05d', $sequence), $sequences))
            ->orderBy('project_code')
            ->get(['id', 'project_code']);
        DB::table('project_report_series')->insert($projects->map(function ($project) use ($now): array {
            $sequence = (int) substr($project->project_code, -5);
            $quarter = (($sequence - 1) % 4) + 1;

            return [
                'project_id' => $project->id,
                'document_type' => 'project-accomplishment',
                'reporting_year' => 2026,
                'reporting_period' => 'Q'.$quarter,
                'period_start_date' => sprintf('2026-%02d-01', (($quarter - 1) * 3) + 1),
                'period_end_date' => sprintf('2026-%02d-%02d', $quarter * 3, in_array($quarter * 3, [3, 12], true) ? 31 : 30),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        })->all());

        $series = DB::table('project_report_series')
            ->whereIn('project_id', $projects->pluck('id'))
            ->orderBy('project_id')
            ->get(['id', 'project_id', 'reporting_period']);
        DB::table('research')->insert($series->values()->map(function ($reportSeries, int $index) use ($agencyId, $userId, $now, $sequences): array {
            $sequence = $sequences[$index];

            return [
                'slug' => sprintf('phase7b1-benchmark-%05d', $sequence),
                'agency_id' => $agencyId,
                'uploaded_by' => $userId,
                'title' => sprintf('Benchmark PAR %05d', $sequence),
                'document_type' => 'project-accomplishment',
                'project_report_series_id' => $reportSeries->id,
                'publication_year' => 2026,
                'category' => 'Project Accomplishment Report',
                'status' => $sequence % 3 === 0 ? 'approved' : 'submitted',
                'access_level' => 'restricted',
                'revision_number' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        })->all());

        $research = DB::table('research')
            ->whereIn('slug', array_map(fn (int $sequence): string => sprintf('phase7b1-benchmark-%05d', $sequence), $sequences))
            ->orderBy('slug')
            ->get(['id', 'slug', 'project_report_series_id']);
        $seriesById = $series->keyBy('id');
        DB::table('research_report_details')->insert($research->map(function ($report) use ($seriesById, $now): array {
            $reportSeries = $seriesById[$report->project_report_series_id];
            $quarter = (int) substr($reportSeries->reporting_period, 1);

            return [
                'research_id' => $report->id,
                'reporting_period' => $reportSeries->reporting_period,
                'period_start_date' => sprintf('2026-%02d-01', (($quarter - 1) * 3) + 1),
                'period_end_date' => sprintf('2026-%02d-%02d', $quarter * 3, in_array($quarter * 3, [3, 12], true) ? 31 : 30),
                'financial_as_of_date' => sprintf('2026-%02d-%02d', $quarter * 3, in_array($quarter * 3, [3, 12], true) ? 31 : 30),
                'period_allotted_budget' => 1000,
                'period_released_amount' => 800,
                'period_obligated_amount' => 700,
                'period_utilized_amount' => 600,
                'allotted_budget' => 4000,
                'released_amount' => 3200,
                'obligated_amount' => 2800,
                'utilized_amount' => 2400,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        })->all());
    }
}

$service = app(ProjectReportAnalyticsService::class);
$measurements = [];
$current = $measureExisting ? (int) DB::table('research')->where('agency_id', $agencyId)->count() : 0;
$targets = $measureExisting ? [$current] : [100, 1000, 5000];
foreach ($targets as $target) {
    if (! $measureExisting) {
        appendReports($current + 1, $target, $agencyId, $userId, $now);
    }
    $current = $target;
    DB::flushQueryLog();
    DB::enableQueryLog();
    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
    $memoryBefore = memory_get_usage(true);
    $started = hrtime(true);
    $overview = $service->overview([
        'report_type' => 'project-accomplishment',
        'publication_year' => 2026,
        'period_date_from' => '2026-04-01',
        'period_date_to' => '2026-12-31',
        'count_mode' => 'logical',
    ], $agencyId);
    $elapsedMilliseconds = (hrtime(true) - $started) / 1_000_000;
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $measurements[] = [
        'dataset_reports' => $target,
        'matching_reports' => $overview['summary']['counted_reports'],
        'elapsed_ms' => round($elapsedMilliseconds, 2),
        'query_count' => count($queries),
        'database_query_ms' => round(array_sum(array_column($queries, 'time')), 2),
        'peak_memory_delta_mb' => round((memory_get_peak_usage(true) - $memoryBefore) / 1048576, 2),
    ];
}

$explain = DB::select(<<<'SQL'
    explain format=json
    select research.id
    from research
    where research.agency_id = ?
      and research.document_type = 'project-accomplishment'
      and research.status <> 'superseded'
      and research.archived_at is null
      and exists (
          select 1
          from research_report_details
          where research_report_details.research_id = research.id
            and research_report_details.period_end_date >= '2026-04-01'
            and research_report_details.period_start_date <= '2026-12-31'
      )
SQL, [$agencyId]);

echo json_encode([
    'identity' => $identity,
    'measurements' => $measurements,
    'explain' => json_decode($explain[0]->EXPLAIN, true),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
