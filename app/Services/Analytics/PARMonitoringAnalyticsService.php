<?php

namespace App\Services\Analytics;

use App\Models\Research;

class PARMonitoringAnalyticsService
{
    /** @return array{reports: array<string, array<string, mixed>>} */
    public function emptyState(): array
    {
        return ['reports' => []];
    }

    /** @param array{reports: array<string, array<string, mixed>>} $state */
    public function capture(array &$state, Research $research, string $reportType): void
    {
        $series = $research->projectReportSeries;
        $key = $series ? 'series:'.$series->id : 'legacy:'.$research->id;
        $candidate = $this->snapshot($research, $reportType);
        $current = $state['reports'][$key] ?? null;

        if (! $current) {
            $state['reports'][$key] = $candidate;

            return;
        }

        $candidate['version_count'] = $current['version_count'] + 1;
        if ($this->isLaterVersion($candidate, $current)) {
            $state['reports'][$key] = $candidate;
        } else {
            $state['reports'][$key]['version_count']++;
        }
    }

    /**
     * @param  array{reports: array<string, array<string, mixed>>}  $state
     * @return array<string, mixed>
     */
    public function finalize(array $state): array
    {
        $reports = collect($state['reports'])->values();
        $series = $reports->whereNotNull('series_id');
        $projects = $reports->whereNotNull('project_id')->groupBy('project_id');
        $parReports = $reports->where('report_type', ReportTypeResolver::PROJECT_ACCOMPLISHMENT);

        $periodFinancial = $this->emptyFinancial();
        $physical = [];
        $periods = [];
        $issueStatuses = [];
        $actionStatuses = [];
        $actionOwners = [];
        $activityTargets = [];
        $issuesTotal = 0;
        $unresolvedIssues = 0;
        $actionsTotal = 0;
        $overdueActions = 0;
        $dueTodayActions = 0;
        $activitiesTotal = 0;

        foreach ($parReports as $report) {
            $periodKey = ($report['reporting_year'] ?? 'Unknown').'|'.($report['reporting_period'] ?? 'Not reported');
            $periods[$periodKey] = ($periods[$periodKey] ?? 0) + 1;
            $this->addFinancial($periodFinancial, $report['period_financial']);

            foreach ($report['performance'] as $item) {
                $unit = $this->unit($item['unit']);
                $physical[$unit] ??= [
                    'unit' => $unit,
                    'indicator_count' => 0,
                    'indicators_with_target' => 0,
                    'indicators_with_actual' => 0,
                    'target' => '0.0000',
                    'actual' => '0.0000',
                    'variance' => '0.0000',
                ];
                $physical[$unit]['indicator_count']++;
                if (Decimal::isReported($item['target'])) {
                    $physical[$unit]['indicators_with_target']++;
                    $physical[$unit]['target'] = Decimal::add($physical[$unit]['target'], $item['target'], 4);
                }
                if (Decimal::isReported($item['actual'])) {
                    $physical[$unit]['indicators_with_actual']++;
                    $physical[$unit]['actual'] = Decimal::add($physical[$unit]['actual'], $item['actual'], 4);
                }
                if (Decimal::isReported($item['variance'])) {
                    $physical[$unit]['variance'] = Decimal::add($physical[$unit]['variance'], $item['variance'], 4);
                }
            }

            foreach ($report['issues'] as $issue) {
                $status = $issue['status'] ?: 'open';
                $issuesTotal++;
                $issueStatuses[$status] = ($issueStatuses[$status] ?? 0) + 1;
                if ($status !== 'resolved') {
                    $unresolvedIssues++;
                }
            }

            foreach ($report['actions'] as $action) {
                $status = $action['status'] ?: 'planned';
                $owner = trim((string) $action['owner']) ?: 'Unassigned';
                $actionsTotal++;
                $actionStatuses[$status] = ($actionStatuses[$status] ?? 0) + 1;
                $actionOwners[$owner] ??= ['owner' => $owner, 'count' => 0, 'overdue' => 0];
                $actionOwners[$owner]['count']++;

                if ($status !== 'completed' && $action['due_date']) {
                    if ($action['due_date'] < now()->toDateString()) {
                        $overdueActions++;
                        $actionOwners[$owner]['overdue']++;
                    } elseif ($action['due_date'] === now()->toDateString()) {
                        $dueTodayActions++;
                    }
                }
            }

            foreach ($report['activities'] as $activity) {
                $activitiesTotal++;
                if (Decimal::isReported($activity['target'])) {
                    $unit = $this->unit($activity['unit']);
                    $activityTargets[$unit] = Decimal::add($activityTargets[$unit] ?? '0.0000', $activity['target'], 4);
                }
            }
        }

        $latestProjectReports = $parReports
            ->whereNotNull('project_id')
            ->groupBy('project_id')
            ->map(fn ($reports) => $reports->sortByDesc(fn (array $report): string => $this->cumulativeSortKey($report))->first());
        $cumulativeFinancial = $this->emptyFinancial();
        foreach ($latestProjectReports as $report) {
            $this->addFinancial($cumulativeFinancial, $report['cumulative_financial']);
        }

        $historyLimit = 100;
        $projectHistory = $projects->map(function ($reports, int|string $projectId): array {
            $first = $reports->first();

            return [
                'project_id' => (int) $projectId,
                'project_code' => $first['project_code'],
                'project_title' => $first['project_title'],
                'logical_report_count' => $reports->count(),
                'periods' => $reports->map(fn (array $report): array => [
                    'report_type' => $report['report_type'],
                    'reporting_year' => $report['reporting_year'],
                    'reporting_period' => $report['reporting_period'],
                    'workflow_status' => $report['workflow_status'],
                ])->sortByDesc(fn (array $period): string => sprintf('%04d-%s', $period['reporting_year'] ?? 0, $period['reporting_period'] ?? ''))->values()->all(),
            ];
        })->sortBy('project_title')->values();

        return [
            'counting' => [
                'research_version_count' => $reports->sum('version_count'),
                'logical_report_count' => $reports->count(),
                'logical_report_series_count' => $series->count(),
                'logical_project_count' => $projects->count(),
                'legacy_unassociated_report_count' => $reports->whereNull('series_id')->count(),
            ],
            'par' => [
                'logical_report_count' => $parReports->count(),
                'by_reporting_year_period' => collect($periods)->map(function (int $count, string $key): array {
                    [$year, $period] = explode('|', $key, 2);

                    return ['reporting_year' => $year === 'Unknown' ? null : (int) $year, 'reporting_period' => $period, 'count' => $count];
                })->sortBy([['reporting_year', 'desc'], ['reporting_period', 'asc']])->values()->all(),
                'period_financial' => $this->finalizeFinancial($periodFinancial, 'released_amount'),
                'cumulative_financial_latest_by_project' => array_merge(
                    $this->finalizeFinancial($cumulativeFinancial, 'released_amount'),
                    [
                        'project_count' => $latestProjectReports->count(),
                        'excluded_unassociated_reports' => $parReports->whereNull('project_id')->count(),
                    ],
                ),
                'cumulative_selection' => $this->cumulativeSelectionSummary(
                    $parReports,
                    $latestProjectReports,
                ),
                'physical_by_unit' => collect($physical)->map(function (array $group): array {
                    $group['accomplishment_percentage'] = Decimal::percentage($group['actual'], $group['target'], 4);

                    return $group;
                })->sortBy('unit')->values()->all(),
                'issues' => [
                    'total' => $issuesTotal,
                    'unresolved' => $unresolvedIssues,
                    'by_status' => $this->counts($issueStatuses),
                ],
                'corrective_actions' => [
                    'total' => $actionsTotal,
                    'overdue' => $overdueActions,
                    'due_today' => $dueTodayActions,
                    'by_status' => $this->counts($actionStatuses),
                    'by_owner' => collect($actionOwners)->sortByDesc('count')->values()->all(),
                ],
                'next_period_activities' => [
                    'total' => $activitiesTotal,
                    'targets_by_unit' => collect($activityTargets)->map(fn (string $target, string $unit): array => [
                        'unit' => $unit,
                        'target' => $target,
                    ])->sortBy('unit')->values()->all(),
                ],
                'project_reporting_history' => $projectHistory->take($historyLimit)->all(),
                'project_reporting_history_meta' => [
                    'total' => $projectHistory->count(),
                    'returned' => min($projectHistory->count(), $historyLimit),
                    'limit' => $historyLimit,
                    'truncated' => $projectHistory->count() > $historyLimit,
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function snapshot(Research $research, string $reportType): array
    {
        $series = $research->projectReportSeries;
        $project = $series?->project;
        $detail = $research->reportDetail;

        return [
            'research_id' => $research->id,
            'version_count' => 1,
            'revision_number' => (int) ($research->revision_number ?? 1),
            'series_id' => $series?->id,
            'project_id' => $project?->id,
            'project_code' => $project?->project_code,
            'project_title' => $project?->title,
            'report_type' => $reportType,
            'reporting_year' => $series?->reporting_year ?? $research->publication_year,
            'reporting_period' => $series?->reporting_period ?? $detail?->reporting_period,
            'workflow_status' => $research->status,
            'period_start_date' => $series?->period_start_date?->toDateString() ?? $detail?->period_start_date?->toDateString(),
            'period_end_date' => $series?->period_end_date?->toDateString() ?? $detail?->period_end_date?->toDateString(),
            'financial_as_of_date' => $detail?->financial_as_of_date?->toDateString(),
            'period_sort' => sprintf(
                '%04d-%02d-%020d',
                $series?->reporting_year ?? $research->publication_year ?? 0,
                $this->periodRank($series?->reporting_period ?? $detail?->reporting_period),
                $research->id,
            ),
            'period_financial' => [
                'allotted_amount' => $detail?->period_allotted_budget,
                'released_amount' => $detail?->period_released_amount,
                'obligated_amount' => $detail?->period_obligated_amount,
                'utilized_amount' => $detail?->period_utilized_amount,
            ],
            'cumulative_financial' => [
                'allotted_amount' => $detail?->allotted_budget,
                'released_amount' => $detail?->released_amount,
                'obligated_amount' => $detail?->obligated_amount,
                'utilized_amount' => $detail?->utilized_amount,
            ],
            'performance' => $research->performanceItems->map(fn ($item): array => [
                'unit' => $item->unit,
                'target' => $item->target_numeric_value,
                'actual' => $item->actual_numeric_value,
                'variance' => $item->physical_variance,
            ])->all(),
            'issues' => $research->parIssues->map(fn ($issue): array => ['status' => $issue->status])->all(),
            'actions' => $research->parCorrectiveActions->map(fn ($action): array => [
                'status' => $action->status,
                'owner' => $action->owner,
                'due_date' => $action->due_date?->toDateString(),
            ])->all(),
            'activities' => $research->parNextPeriodActivities->map(fn ($activity): array => [
                'unit' => $activity->target_unit,
                'target' => $activity->target_value,
            ])->all(),
        ];
    }

    /** @param array<string, mixed> $candidate @param array<string, mixed> $current */
    private function isLaterVersion(array $candidate, array $current): bool
    {
        return [$candidate['revision_number'], $candidate['research_id']] > [$current['revision_number'], $current['research_id']];
    }

    /** @param array<string, mixed> $report */
    private function cumulativeSortKey(array $report): string
    {
        return sprintf(
            '%04d-%02d-%s-%s-%010d-%020d',
            $report['reporting_year'] ?? 0,
            $this->periodRank($report['reporting_period']),
            $report['period_end_date'] ?? '0000-00-00',
            $report['financial_as_of_date'] ?? '0000-00-00',
            $report['revision_number'],
            $report['research_id'],
        );
    }

    /**
     * Workflow status is deliberately not a precedence input. Consumers select a
     * workflow status through the existing filter when they need an approved-only
     * or submitted-only view.
     *
     * @return array<string, mixed>
     */
    private function cumulativeSelectionSummary(mixed $parReports, mixed $latestProjectReports): array
    {
        $associated = $parReports->whereNotNull('project_id');
        $samePeriodGroups = $associated->groupBy(fn (array $report): string => implode('|', [
            $report['project_id'],
            $report['reporting_year'] ?? 'unknown',
            $report['reporting_period'] ?? 'unknown',
        ]));

        $missingAsOf = $associated->filter(fn (array $report): bool => $this->hasFinancialData($report['cumulative_financial'])
            && $report['financial_as_of_date'] === null
        )->count();
        $outsidePeriod = $associated->filter(function (array $report): bool {
            $asOf = $report['financial_as_of_date'];
            if ($asOf === null) {
                return false;
            }

            return ($report['period_start_date'] !== null && $asOf < $report['period_start_date'])
                || ($report['period_end_date'] !== null && $asOf > $report['period_end_date']);
        })->count();

        return [
            'policy' => 'reporting-year, reporting-period, period-end-date, financial-as-of-date, revision, research-id',
            'workflow_precedence' => 'none; use workflow_status filter',
            'selected_workflow_statuses' => $this->counts(
                $latestProjectReports->countBy('workflow_status')->all(),
            ),
            'missing_financial_as_of_date' => $missingAsOf,
            'financial_as_of_outside_period' => $outsidePeriod,
            'same_project_period_candidate_groups' => $samePeriodGroups
                ->filter(fn ($reports): bool => $reports->count() > 1)
                ->count(),
        ];
    }

    /** @param array<string, mixed> $financial */
    private function hasFinancialData(array $financial): bool
    {
        return collect($financial)->contains(fn (mixed $value): bool => Decimal::isReported($value));
    }

    /** @return array<string, mixed> */
    private function emptyFinancial(): array
    {
        return [
            'reports_with_data' => 0,
            'reports_without_data' => 0,
            'allotted_amount' => '0.00',
            'released_amount' => '0.00',
            'obligated_amount' => '0.00',
            'utilized_amount' => '0.00',
        ];
    }

    /** @param array<string, mixed> $aggregate @param array<string, mixed> $financial */
    private function addFinancial(array &$aggregate, array $financial): void
    {
        $reported = collect($financial)->contains(fn (mixed $value): bool => Decimal::isReported($value));
        $aggregate[$reported ? 'reports_with_data' : 'reports_without_data']++;
        if (! $reported) {
            return;
        }
        foreach (['allotted_amount', 'released_amount', 'obligated_amount', 'utilized_amount'] as $field) {
            if (Decimal::isReported($financial[$field] ?? null)) {
                $aggregate[$field] = Decimal::add($aggregate[$field], $financial[$field]);
            }
        }
    }

    /** @param array<string, mixed> $financial @return array<string, mixed> */
    private function finalizeFinancial(array $financial, string $denominator): array
    {
        $financial['utilization_percentage'] = Decimal::percentage(
            $financial['utilized_amount'],
            $financial[$denominator],
        );

        return $financial;
    }

    /** @param array<string, int> $counts @return list<array{status: string, count: int}> */
    private function counts(array $counts): array
    {
        return collect($counts)->map(fn (int $count, string $status): array => [
            'status' => $status,
            'count' => $count,
        ])->sortBy('status')->values()->all();
    }

    private function unit(mixed $unit): string
    {
        $normalized = is_string($unit) ? trim(mb_strtolower($unit)) : '';

        return $normalized === '' ? 'not reported' : $normalized;
    }

    private function periodRank(?string $period): int
    {
        return ['Q1' => 1, 'Q2' => 2, 'Q3' => 3, 'Q4' => 4, 'Annual' => 5, 'Final' => 6][$period] ?? 0;
    }
}
