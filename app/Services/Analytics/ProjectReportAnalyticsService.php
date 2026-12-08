<?php

namespace App\Services\Analytics;

use App\Models\Research;
use App\Services\Reports\DocumentTypeResolver;
use App\Support\Statuses;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

class ProjectReportAnalyticsService
{
    private const AGGREGATE_CHUNK_SIZE = 500;

    public const REPORT_TYPES = [
        ReportTypeResolver::TERMINAL_REPORT,
        ReportTypeResolver::PROJECT_ACCOMPLISHMENT,
    ];

    public const REPORTING_PERIODS = ['Q1', 'Q2', 'Q3', 'Q4', 'Annual', 'Final'];

    public const COMPLETENESS = ['not_started', 'incomplete', 'complete'];

    public const BUDGET_CLASSIFICATIONS = [
        'not_reported',
        'not_utilized',
        'low',
        'moderate',
        'high',
        'fully_utilized',
        'overutilized',
    ];

    public const ACCOMPLISHMENT_CLASSIFICATIONS = [
        'not_reported',
        'not_started',
        'in_progress',
        'substantially_complete',
        'complete',
    ];

    public const SORTS = [
        'created_at',
        'title',
        'publication_year',
        'workflow_status',
        'reporting_period',
        'project_start_date',
        'project_end_date',
        'allotted_budget',
        'utilized_amount',
    ];

    public function __construct(
        private readonly ReportTypeResolver $reportTypeResolver,
        private readonly ReportCompletenessService $completeness,
        private readonly BudgetUtilizationService $budget,
        private readonly ProjectAccomplishmentService $accomplishment,
        private readonly PARMonitoringAnalyticsService $parMonitoring,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters, ?int $agencyScope = null, bool $allowAgencyFilter = false): array
    {
        return $this->summaryFromBundle(
            $this->aggregateBundle($filters, $agencyScope, $allowAgencyFilter),
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function status(array $filters, ?int $agencyScope = null, bool $allowAgencyFilter = false): array
    {
        return $this->statusFromBundle(
            $this->aggregateBundle($filters, $agencyScope, $allowAgencyFilter),
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function budget(array $filters, ?int $agencyScope = null, bool $allowAgencyFilter = false, bool $includeAgencyGroups = false): array
    {
        return $this->budgetFromBundle(
            $this->aggregateBundle($filters, $agencyScope, $allowAgencyFilter),
            $includeAgencyGroups,
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function agencyComparison(array $filters): array
    {
        return $this->agenciesFromBundle($this->aggregateBundle($filters, null, true));
    }

    /**
     * Return every aggregate panel from one bounded pass through matching reports.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function overview(array $filters, ?int $agencyScope = null, bool $allowAgencyFilter = false, bool $includeAgencies = false): array
    {
        $bundle = $this->aggregateBundle($filters, $agencyScope, $allowAgencyFilter);

        return [
            'summary' => $this->summaryFromBundle($bundle),
            'status' => $this->statusFromBundle($bundle),
            'budget' => $this->budgetFromBundle($bundle, $includeAgencies),
            'agencies' => $includeAgencies ? $this->agenciesFromBundle($bundle) : [],
            'monitoring' => $bundle['monitoring'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function aggregateBundle(array $filters, ?int $agencyScope, bool $allowAgencyFilter): array
    {
        $bundle = [
            'count_mode' => ($filters['count_mode'] ?? 'versions') === 'logical' ? 'logical' : 'versions',
            'total' => 0,
            'types' => array_fill_keys(self::REPORT_TYPES, 0),
            'workflow' => array_fill_keys(Statuses::RESEARCH, 0),
            'classifications' => [
                'completeness' => array_fill_keys(self::COMPLETENESS, 0),
                'budget' => array_fill_keys(self::BUDGET_CLASSIFICATIONS, 0),
                'accomplishment' => array_fill_keys(self::ACCOMPLISHMENT_CLASSIFICATIONS, 0),
            ],
            'financial' => $this->emptyFinancialGroup(),
            'by_report_type' => [],
            'by_reporting_period' => [],
            'by_agency' => [],
            'monitoring_state' => $this->parMonitoring->emptyState(),
        ];

        $query = $this->baseQuery($filters, $agencyScope, $allowAgencyFilter);

        $this->chunkReports($query, function (Research $research) use (&$bundle, $filters): void {
            $reportType = $this->reportTypeResolver->resolve($research);
            $reportingPeriod = $research->reportDetail?->reporting_period ?? 'Not reported';
            $agencyKey = (string) $research->agency_id;
            $completeness = $this->completeness->calculate($research)['classification'];
            $budget = $this->budget->calculate($research)['classification'];
            $accomplishment = $this->accomplishment->calculate($research)['classification'];

            if (! $this->matchesClassificationFilters($filters, $completeness, $budget, $accomplishment)) {
                return;
            }

            $bundle['total']++;
            $this->parMonitoring->capture($bundle['monitoring_state'], $research, $reportType);

            if (isset($bundle['types'][$reportType])) {
                $bundle['types'][$reportType]++;
            }

            $bundle['workflow'][$research->status] = ($bundle['workflow'][$research->status] ?? 0) + 1;

            foreach ([
                'completeness' => $completeness,
                'budget' => $budget,
                'accomplishment' => $accomplishment,
            ] as $group => $classification) {
                if (isset($bundle['classifications'][$group][$classification])) {
                    $bundle['classifications'][$group][$classification]++;
                }
            }

            $bundle['by_report_type'][$reportType] ??= $this->emptyFinancialGroup(['key' => $reportType]);
            $bundle['by_reporting_period'][$reportingPeriod] ??= $this->emptyFinancialGroup(['key' => $reportingPeriod]);
            $bundle['by_agency'][$agencyKey] ??= $this->emptyFinancialGroup([
                'agency_id' => $research->agency_id,
                'agency_name' => $research->agency?->name,
                'agency_short_name' => $research->agency?->short_name,
                'complete_count' => 0,
                'incomplete_count' => 0,
            ]);

            if ($completeness === 'complete') {
                $bundle['by_agency'][$agencyKey]['complete_count']++;
            } elseif (in_array($completeness, ['incomplete', 'not_started'], true)) {
                $bundle['by_agency'][$agencyKey]['incomplete_count']++;
            }

            $this->addFinancialReport($bundle['financial'], $research);
            $this->addFinancialReport($bundle['by_report_type'][$reportType], $research);
            $this->addFinancialReport($bundle['by_reporting_period'][$reportingPeriod], $research);
            $this->addFinancialReport($bundle['by_agency'][$agencyKey], $research);
        });

        $bundle['financial'] = $this->finalizeFinancialGroup($bundle['financial']);
        $bundle['by_report_type'] = $this->finalizeFinancialGroups($bundle['by_report_type']);
        $bundle['by_reporting_period'] = $this->finalizeFinancialGroups($bundle['by_reporting_period']);
        $bundle['by_agency'] = $this->finalizeFinancialGroups($bundle['by_agency']);
        $bundle['monitoring'] = $this->parMonitoring->finalize($bundle['monitoring_state']);
        unset($bundle['monitoring_state']);

        return $bundle;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function matchesClassificationFilters(
        array $filters,
        string $completeness,
        string $budget,
        string $accomplishment,
    ): bool {
        return (! filled($filters['completeness'] ?? null) || $filters['completeness'] === $completeness)
            && (! filled($filters['budget_classification'] ?? null) || $filters['budget_classification'] === $budget)
            && (! filled($filters['accomplishment_classification'] ?? null) || $filters['accomplishment_classification'] === $accomplishment);
    }

    /**
     * @param  array<string, mixed>  $bundle
     * @return array<string, mixed>
     */
    private function summaryFromBundle(array $bundle): array
    {
        $financial = $bundle['financial'];

        return [
            'total_reports' => $bundle['total'],
            'terminal_reports' => $bundle['types'][ReportTypeResolver::TERMINAL_REPORT] ?? 0,
            'project_accomplishment_reports' => $bundle['types'][ReportTypeResolver::PROJECT_ACCOMPLISHMENT] ?? 0,
            'complete_reports' => $bundle['classifications']['completeness']['complete'] ?? 0,
            'incomplete_reports' => $bundle['classifications']['completeness']['incomplete'] ?? 0,
            'not_started_reports' => $bundle['classifications']['completeness']['not_started'] ?? 0,
            'submitted_reports' => $bundle['workflow'][Statuses::RESEARCH_SUBMITTED] ?? 0,
            'approved_reports' => $bundle['workflow']['approved'] ?? 0,
            'published_reports' => $bundle['workflow'][Statuses::RESEARCH_PUBLISHED] ?? 0,
            'reports_with_financial_data' => $financial['reports_with_financial_data'],
            'reports_without_financial_data' => $financial['reports_without_financial_data'],
            'reports_with_comparable_budget' => $financial['reports_with_comparable_budget'],
            'total_allotted_budget' => $financial['allotted_budget'],
            'total_released_amount' => $financial['released_amount'],
            'total_obligated_amount' => $financial['obligated_amount'],
            'total_utilized_amount' => $financial['utilized_amount'],
            'total_remaining_balance' => $financial['remaining_balance'],
            'overall_utilization_percentage' => $financial['utilization_percentage'],
            'counting' => $bundle['monitoring']['counting'],
            'count_mode' => $bundle['count_mode'],
            'counted_reports' => $bundle['count_mode'] === 'logical'
                ? $bundle['monitoring']['counting']['logical_report_count']
                : $bundle['monitoring']['counting']['research_version_count'],
        ];
    }

    /**
     * @param  array<string, mixed>  $bundle
     * @return array<string, mixed>
     */
    private function statusFromBundle(array $bundle): array
    {
        return [
            'report_type' => $this->distribution($bundle['types'], self::REPORT_TYPES, $bundle['total']),
            'workflow_status' => $this->distribution($bundle['workflow'], Statuses::RESEARCH, $bundle['total']),
            'completeness' => $this->distribution($bundle['classifications']['completeness'], self::COMPLETENESS, $bundle['total']),
            'accomplishment' => $this->distribution($bundle['classifications']['accomplishment'], self::ACCOMPLISHMENT_CLASSIFICATIONS, $bundle['total']),
        ];
    }

    /**
     * @param  array<string, mixed>  $bundle
     * @return array<string, mixed>
     */
    private function budgetFromBundle(array $bundle, bool $includeAgencyGroups): array
    {
        $payload = [
            'totals' => $bundle['financial'],
            'classification_distribution' => $this->distribution(
                $bundle['classifications']['budget'],
                self::BUDGET_CLASSIFICATIONS,
                $bundle['total'],
            ),
            'by_report_type' => array_values($bundle['by_report_type']),
            'by_reporting_period' => array_values($bundle['by_reporting_period']),
        ];

        if ($includeAgencyGroups) {
            $payload['by_agency'] = array_values($bundle['by_agency']);
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $bundle
     * @return array<int, array<string, mixed>>
     */
    private function agenciesFromBundle(array $bundle): array
    {
        return collect($bundle['by_agency'])
            ->sortBy('agency_name')
            ->values()
            ->map(fn (array $group): array => [
                'agency_id' => $group['agency_id'],
                'agency_name' => $group['agency_name'],
                'agency_short_name' => $group['agency_short_name'],
                'report_count' => $group['report_count'],
                'complete_count' => $group['complete_count'],
                'incomplete_count' => $group['incomplete_count'],
                'allotted_budget' => $group['allotted_budget'],
                'released_amount' => $group['released_amount'],
                'obligated_amount' => $group['obligated_amount'],
                'utilized_amount' => $group['utilized_amount'],
                'remaining_balance' => $group['remaining_balance'],
                'utilization_percentage' => $group['utilization_percentage'],
                'reports_without_financial_data' => $group['reports_without_financial_data'],
                'reports_with_comparable_budget' => $group['reports_with_comparable_budget'],
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function records(array $filters, ?int $agencyScope = null, bool $allowAgencyFilter = false): LengthAwarePaginator
    {
        $perPage = (int) ($filters['per_page'] ?? 15);
        $query = $this->sortedRecordsQuery($filters, $agencyScope, $allowAgencyFilter);

        if (! $this->hasServiceClassificationFilters($filters)) {
            return $query->paginate($perPage);
        }

        $page = Paginator::resolveCurrentPage();
        $offset = ($page - 1) * $perPage;
        $items = [];
        $total = 0;

        foreach ($this->lazyMatchingRecords($query, $filters) as $report) {
            if ($total >= $offset && count($items) < $perPage) {
                $items[] = $report;
            }
            $total++;
        }

        return new Paginator($items, $total, $perPage, $page, ['path' => Paginator::resolveCurrentPath()]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function exportRecords(array $filters, ?int $agencyScope = null, bool $allowAgencyFilter = false, ?int $limit = null): Collection
    {
        $query = $this->sortedRecordsQuery($filters, $agencyScope, $allowAgencyFilter);
        if ($this->hasServiceClassificationFilters($filters)) {
            $records = $this->lazyMatchingRecords($query, $filters);

            return ($limit === null ? $records : $records->take($limit))->collect();
        }

        return $query->when($limit !== null, fn (Builder $query) => $query->limit($limit))->get();
    }

    /**
     * Stream export records in bounded chunks so CSV exports do not retain the
     * complete report dataset in application memory.
     *
     * @param  array<string, mixed>  $filters
     */
    public function lazyExportRecords(array $filters, ?int $agencyScope = null, bool $allowAgencyFilter = false, bool $includeProject = false): LazyCollection
    {
        $query = $this->sortedRecordsQuery($filters, $agencyScope, $allowAgencyFilter);
        if ($includeProject) {
            $query->with('projectReportSeries.project:id,project_code,title');
        }

        return $this->hasServiceClassificationFilters($filters)
            ? $this->lazyMatchingRecords($query, $filters)
            : $query->lazy(200);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function sortedRecordsQuery(array $filters, ?int $agencyScope, bool $allowAgencyFilter): Builder
    {
        $query = $this->baseQuery($filters, $agencyScope, $allowAgencyFilter);
        $this->applySorting($query, $filters);

        return $this->withAnalyticsRelations($query);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function baseQuery(array $filters, ?int $agencyScope, bool $allowAgencyFilter): Builder
    {
        $includeArchived = ($filters['workflow_status'] ?? null) === Statuses::RESEARCH_ARCHIVED;
        $query = Research::query()
            ->when(! $includeArchived, fn (Builder $query) => $query
                ->whereNull('archived_at')
                ->where('status', '!=', Statuses::RESEARCH_ARCHIVED))
            ->where('status', '!=', Statuses::RESEARCH_SUPERSEDED);

        $query->where(function (Builder $reports) use ($filters): void {
            $type = $filters['report_type'] ?? null;
            if (filled($type)) {
                $this->applyReportType($reports, (string) $type);

                return;
            }

            foreach (self::REPORT_TYPES as $reportType) {
                $reports->orWhere(fn (Builder $match) => $this->applyReportType($match, $reportType));
            }
        });

        if ($agencyScope !== null) {
            $query->where('agency_id', $agencyScope);
        } elseif ($allowAgencyFilter && filled($filters['agency_id'] ?? null)) {
            $query->where('agency_id', (int) $filters['agency_id']);
        }

        return $query
            ->when(filled($filters['publication_year'] ?? null), fn (Builder $query) => $query->where('publication_year', (int) $filters['publication_year']))
            ->when(filled($filters['workflow_status'] ?? null), fn (Builder $query) => $query->where('status', $filters['workflow_status']))
            ->when(filled($filters['reporting_period'] ?? null), fn (Builder $query) => $query->whereHas('reportDetail', fn (Builder $query) => $query->where('reporting_period', $filters['reporting_period'])))
            ->when(filled($filters['project_id'] ?? null), fn (Builder $query) => $query->whereHas('projectReportSeries', fn (Builder $query) => $query->where('project_id', (int) $filters['project_id'])))
            ->when(filled($filters['funding_source'] ?? null), fn (Builder $query) => $this->applyFundingSourceFilter($query, (string) $filters['funding_source']))
            ->when(filled($filters['date_from'] ?? null), fn (Builder $query) => $query->whereDate('created_at', '>=', $filters['date_from']))
            ->when(filled($filters['date_to'] ?? null), fn (Builder $query) => $query->whereDate('created_at', '<=', $filters['date_to']))
            ->when(filled($filters['period_date_from'] ?? null), fn (Builder $query) => $query->whereHas('reportDetail', fn (Builder $query) => $query->whereDate('period_end_date', '>=', $filters['period_date_from'])))
            ->when(filled($filters['period_date_to'] ?? null), fn (Builder $query) => $query->whereHas('reportDetail', fn (Builder $query) => $query->whereDate('period_start_date', '<=', $filters['period_date_to'])));
    }

    private function applyReportType(Builder $query, string $reportType): void
    {
        app(DocumentTypeResolver::class)->constrain($query, $reportType);
    }

    private function withAnalyticsRelations(Builder $query): Builder
    {
        return $query
            ->select('research.*')
            ->with([
                'agency:id,name,short_name',
                'reportDetail',
                'performanceItems',
                'files' => function ($query): void {
                    $query->select('id', 'research_id', 'file_type', 'status', 'archived_at');
                    $this->activeReportFiles($query);
                },
            ]);
    }

    private function activeReportFiles(Builder|Relation $query): void
    {
        $query
            ->whereNull('archived_at')
            ->where('status', 'active');
    }

    private function withMonitoringRelations(Builder $query): Builder
    {
        return $this->withAnalyticsRelations($query)->with([
            'projectReportSeries.project:id,agency_id,project_code,title',
            'parIssues:id,research_id,status',
            'parCorrectiveActions:id,research_id,owner,due_date,status',
            'parNextPeriodActivities:id,research_id,target_value,target_unit',
        ]);
    }

    private function applyFundingSourceFilter(Builder $query, string $fundingSource): void
    {
        $driver = DB::connection()->getDriverName();

        $query->where(function (Builder $query) use ($driver, $fundingSource): void {
            if ($driver === 'sqlite') {
                $query
                    ->whereRaw(
                        <<<'SQL'
                        exists (
                            select 1
                            from json_each(research.public_metadata) as metadata
                            where json_extract(metadata.value, '$.key') = 'funding_source'
                              and cast(json_extract(metadata.value, '$.value') as text) = ?
                        )
                        SQL,
                        [$fundingSource],
                    )
                    ->orWhereRaw("json_extract(research.public_metadata, '$.funding_source') = ?", [$fundingSource]);

                return;
            }

            if ($driver === 'mysql') {
                $query
                    ->whereRaw(
                        <<<'SQL'
                        exists (
                            select 1
                            from json_table(research.public_metadata, '$[*]' columns(
                                meta_key varchar(100) path '$.key',
                                meta_value varchar(255) path '$.value'
                            )) as metadata
                            where metadata.meta_key = 'funding_source'
                              and metadata.meta_value = ?
                        )
                        SQL,
                        [$fundingSource],
                    )
                    ->orWhereRaw("json_unquote(json_extract(research.public_metadata, '$.funding_source')) = ?", [$fundingSource]);

                return;
            }

            $query->where('public_metadata->funding_source', $fundingSource);
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applySorting(Builder $query, array $filters): void
    {
        $sort = (string) ($filters['sort'] ?? 'created_at');
        $direction = (string) ($filters['direction'] ?? 'desc');

        if (in_array($sort, ['reporting_period', 'project_start_date', 'project_end_date', 'allotted_budget', 'utilized_amount'], true)) {
            $query
                ->leftJoin('research_report_details as analytics_sort_details', 'analytics_sort_details.research_id', '=', 'research.id')
                ->orderBy('analytics_sort_details.'.$sort, $direction)
                ->orderBy('research.id', 'asc');

            return;
        }

        $column = $sort === 'workflow_status' ? 'status' : $sort;

        $query->orderBy('research.'.$column, $direction)->orderBy('research.id', 'asc');
    }

    /**
     * @return array<string, int>
     */
    private function workflowCounts(Builder $query): array
    {
        return (clone $query)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function reportTypeCounts(Builder $query): array
    {
        $counts = array_fill_keys(self::REPORT_TYPES, 0);

        $this->chunkReports($query, function (Research $research) use (&$counts): void {
            $type = $this->reportTypeResolver->resolve($research);

            if (isset($counts[$type])) {
                $counts[$type]++;
            }
        });

        return $counts;
    }

    /**
     * @return array{completeness: array<string, int>, budget: array<string, int>, accomplishment: array<string, int>}
     */
    private function classificationCounts(Builder $query): array
    {
        $counts = [
            'completeness' => array_fill_keys(self::COMPLETENESS, 0),
            'budget' => array_fill_keys(self::BUDGET_CLASSIFICATIONS, 0),
            'accomplishment' => array_fill_keys(self::ACCOMPLISHMENT_CLASSIFICATIONS, 0),
        ];

        $this->chunkReports($query, function (Research $research) use (&$counts): void {
            $completeness = $this->completeness->calculate($research)['classification'];
            $budget = $this->budget->calculate($research)['classification'];
            $accomplishment = $this->accomplishment->calculate($research)['classification'];

            if (isset($counts['completeness'][$completeness])) {
                $counts['completeness'][$completeness]++;
            }

            if (isset($counts['budget'][$budget])) {
                $counts['budget'][$budget]++;
            }

            if (isset($counts['accomplishment'][$accomplishment])) {
                $counts['accomplishment'][$accomplishment]++;
            }
        });

        return $counts;
    }

    /**
     * @return array<string, mixed>
     */
    private function financialAggregate(Builder $query): array
    {
        $group = $this->emptyFinancialGroup();

        $this->chunkReports($query, function (Research $research) use (&$group): void {
            $this->addFinancialReport($group, $research);
        });

        return $this->finalizeFinancialGroup($group);
    }

    /**
     * @param  callable(Research): string  $keyResolver
     * @param  null|callable(Research): array<string, mixed>  $metaResolver
     * @return array<string, array<string, mixed>>
     */
    private function groupedFinancials(Builder $query, callable $keyResolver, ?callable $metaResolver = null): array
    {
        $groups = [];

        $this->chunkReports($query, function (Research $research) use (&$groups, $keyResolver, $metaResolver): void {
            $key = $keyResolver($research);
            $groups[$key] ??= $this->emptyFinancialGroup(array_merge(['key' => $key], $metaResolver ? $metaResolver($research) : []));

            $this->addFinancialReport($groups[$key], $research);
        });

        return collect($groups)
            ->map(fn (array $group): array => $this->finalizeFinancialGroup($group))
            ->all();
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function emptyFinancialGroup(array $meta = []): array
    {
        return array_merge($meta, [
            'report_count' => 0,
            'reports_with_financial_data' => 0,
            'reports_without_financial_data' => 0,
            'allotted_budget' => null,
            'released_amount' => null,
            'obligated_amount' => null,
            'utilized_amount' => null,
            'reports_with_comparable_budget' => 0,
            'comparable_allotted_budget' => null,
            'comparable_utilized_amount' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $group
     */
    private function addFinancialReport(array &$group, Research $research): void
    {
        $detail = $research->reportDetail;
        $group['report_count']++;

        if (! $detail || ! $this->hasAnyFinancialData($detail)) {
            $group['reports_without_financial_data']++;

            return;
        }

        $group['reports_with_financial_data']++;

        foreach (['allotted_budget', 'released_amount', 'obligated_amount', 'utilized_amount'] as $field) {
            if (Decimal::isReported($detail->{$field})) {
                $group[$field] = Decimal::add($group[$field], $detail->{$field});
            }
        }

        if (Decimal::isReported($detail->allotted_budget) && Decimal::isReported($detail->utilized_amount)) {
            $group['reports_with_comparable_budget']++;
            $group['comparable_allotted_budget'] = Decimal::add($group['comparable_allotted_budget'], $detail->allotted_budget);
            $group['comparable_utilized_amount'] = Decimal::add($group['comparable_utilized_amount'], $detail->utilized_amount);
        }
    }

    /**
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    private function finalizeFinancialGroup(array $group): array
    {
        $group['remaining_balance'] = Decimal::subtract(
            $group['comparable_allotted_budget'],
            $group['comparable_utilized_amount'],
        );
        $group['utilization_percentage'] = Decimal::percentage(
            $group['comparable_utilized_amount'],
            $group['comparable_allotted_budget'],
        );
        unset($group['comparable_allotted_budget'], $group['comparable_utilized_amount']);

        return $group;
    }

    /**
     * @param  array<string, array<string, mixed>>  $groups
     * @return array<string, array<string, mixed>>
     */
    private function finalizeFinancialGroups(array $groups): array
    {
        return collect($groups)
            ->map(fn (array $group): array => $this->finalizeFinancialGroup($group))
            ->all();
    }

    private function hasAnyFinancialData(mixed $detail): bool
    {
        return collect([
            $detail->allotted_budget,
            $detail->released_amount,
            $detail->obligated_amount,
            $detail->utilized_amount,
        ])->contains(fn (mixed $value): bool => Decimal::isReported($value));
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<int, string>  $keys
     * @return array<int, array{key: string, count: int, percentage: float|null}>
     */
    private function distribution(array $counts, array $keys, int $total): array
    {
        return collect($keys)
            ->map(fn (string $key): array => [
                'key' => $key,
                'count' => (int) ($counts[$key] ?? 0),
                'percentage' => $total > 0 ? round(((int) ($counts[$key] ?? 0) / $total) * 100, 2) : null,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  callable(Research): void  $callback
     */
    private function chunkReports(Builder $query, callable $callback): void
    {
        $this->withMonitoringRelations((clone $query)->reorder('research.id'))
            ->chunkById(self::AGGREGATE_CHUNK_SIZE, function (Collection $reports) use ($callback): void {
                $reports->each($callback);
            }, 'research.id', 'id');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LazyCollection<int, Research>
     */
    private function lazyMatchingRecords(Builder $query, array $filters): LazyCollection
    {
        return $query->lazy(200)->filter(fn (Research $research): bool => (! filled($filters['completeness'] ?? null) || $this->completeness->calculate($research)['classification'] === $filters['completeness'])
            && (! filled($filters['budget_classification'] ?? null) || $this->budget->calculate($research)['classification'] === $filters['budget_classification'])
            && (! filled($filters['accomplishment_classification'] ?? null) || $this->accomplishment->calculate($research)['classification'] === $filters['accomplishment_classification']));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function hasServiceClassificationFilters(array $filters): bool
    {
        return filled($filters['completeness'] ?? null)
            || filled($filters['budget_classification'] ?? null)
            || filled($filters['accomplishment_classification'] ?? null);
    }
}
