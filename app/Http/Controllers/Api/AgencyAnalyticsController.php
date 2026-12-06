<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccessRequest;
use App\Models\Research;
use App\Models\ResearchAnalyticsEvent;
use App\Models\ResearchFile;
use App\Services\Reports\DocumentTypeResolver;
use App\Support\ApiResponse;
use App\Support\CsvExport;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class AgencyAnalyticsController extends Controller
{
    private const CATEGORY_COLORS = ['#1e3a8a', '#009966', '#f97316', '#7c3aed', '#64748b', '#dc2626'];

    private const DASHBOARD_RECORD_LIMIT = 5000;

    private const PDF_RECORD_LIMIT = 500;

    private ?array $cachedFilterOptions = null;

    private array $legacyDocumentTypes = [];

    public function show(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $includeRecords = $request->query('view') !== 'summary';
        $records = $this->filteredResearch($request, $filters, $includeRecords);
        $previousTotals = $filters['year'] === 'all'
            ? null
            : $this->comparisonTotals($request, [
                ...$filters,
                'year' => (string) ((int) $filters['year'] - 1),
            ]);
        $downloadActivity = $this->downloadActivity($request, $records, $includeRecords);

        return ApiResponse::success('Agency analytics retrieved.', [
            'filters' => $filters,
            'summaryMetrics' => $this->summaryMetrics($records, $previousTotals),
            'yearlyPublications' => $this->yearlyPublications($records),
            'categoryDistribution' => $this->categoryDistribution($records),
            'sdgContributions' => $this->sdgContributions($records),
            'mostAccessedResearch' => $this->mostAccessedResearch($records),
            'accessRequestBreakdown' => $this->accessRequestBreakdown($records),
            'downloadTrends' => $downloadActivity['trends'],
            'downloadActivityYear' => $downloadActivity['year'],
            ...($includeRecords ? [
                'records' => $records->map(fn (Research $research): array => $this->analyticsRecord(
                    $research,
                    $downloadActivity['byResearch'][(string) $research->id],
                ))->values(),
            ] : []),
            'filterOptions' => $this->filterOptions($request),
        ]);
    }

    public function options(Request $request): JsonResponse
    {
        return ApiResponse::success('Agency analytics filter options retrieved.', $this->filterOptions($request));
    }

    public function export(Request $request): Response
    {
        $format = $request->string('format', 'csv')->lower()->toString();
        abort_unless(in_array($format, ['csv', 'pdf'], true), 422, 'Unsupported report format.');

        $filters = $this->filters($request);
        if ($format === 'pdf') {
            return $this->pdfExport($request, $filters);
        }

        $fileName = 'agency-research-analytics-'.($filters['year'] !== 'all' ? $filters['year'] : 'all-years').'.csv';

        return response()->streamDownload(function () use ($request, $filters): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['ID', 'Title', 'Category', 'Year', 'Status', 'Access Type', 'Downloads', 'Views']);

            foreach ($this->lazyFilteredResearch($request, $filters) as $research) {
                fputcsv($handle, CsvExport::row([
                    $research->id,
                    $research->title,
                    $research->category,
                    $research->publication_year,
                    $this->analyticsStatus($research->status),
                    $this->accessType($research->access_level, $research->external_url),
                    (int) $research->downloads,
                    (int) $research->views_count,
                ]));
            }

            fclose($handle);
        }, $fileName, ['Content-Type' => 'text/csv']);
    }

    private function pdfExport(Request $request, array $filters): Response
    {
        $exportRecords = $this->lazyFilteredResearch($request, $filters)
            ->take(self::PDF_RECORD_LIMIT + 1)
            ->collect();
        $isTruncated = $exportRecords->count() > self::PDF_RECORD_LIMIT;
        $records = $exportRecords->take(self::PDF_RECORD_LIMIT);
        $records->each(function (Research $research): void {
            $research->setAttribute('analytics_status', $this->analyticsStatus($research->status));
            $research->setAttribute('analytics_access_type', $this->accessType($research->access_level, $research->external_url));
        });
        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);

        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('reports.agency.analytics', [
            'agency' => $request->user()->agency,
            'records' => $records,
            'filters' => $filters,
            'generatedAt' => now(),
            'isTruncated' => $isTruncated,
            'recordLimit' => self::PDF_RECORD_LIMIT,
            'publishedCount' => $records->whereIn('status', ['approved', 'published'])->count(),
        ])->render());
        $pdf->setPaper('a4', 'landscape');
        $pdf->render();

        $year = $filters['year'] !== 'all' ? $filters['year'] : 'all-years';

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="agency-research-analytics-'.$year.'.pdf"',
        ]);
    }

    private function baseResearch(Request $request): Builder
    {
        $agencyId = $request->user()->agency_id;

        return Research::query()
            ->where('agency_id', $agencyId)
            ->whereNull('archived_at')
            ->whereNull('superseded_by_id')
            ->whereNotIn('status', ['archived', 'superseded'])
            ->with([
                'files' => fn ($query) => $query
                    ->whereNull('archived_at')
                    ->where('status', 'active')
                    ->orderByDesc('uploaded_at')
                    ->orderByDesc('id'),
            ])
            ->withCount([
                'analyticsEvents as views_count' => fn (Builder $query) => $query
                    ->where('agency_id', $agencyId)
                    ->where('event_type', 'view'),
                'accessRequests',
            ]);
    }

    private function filteredResearch(Request $request, array $filters, bool $includeFiles): Collection
    {
        $records = $this->filteredResearchQuery($request, $filters)
            ->when(! $includeFiles, fn (Builder $query) => $query->without('files'))
            ->limit(self::DASHBOARD_RECORD_LIMIT + 1)
            ->get();

        $this->ensureDashboardLimit($records);

        return $records;
    }

    private function filteredResearchQuery(Request $request, array $filters): Builder
    {
        return $this->baseResearch($request)
            ->when($filters['year'] !== 'all', fn ($query) => $query->where('publication_year', (int) $filters['year']))
            ->when($filters['category'] !== 'all', fn ($query) => $query->where('category', $filters['category']))
            ->when($filters['status'] !== 'all', function ($query) use ($filters): void {
                $statuses = match ($filters['status']) {
                    'approved' => ['approved', 'published'],
                    'pending' => ['draft', 'submitted', 'under_review'],
                    'denied' => ['rejected'],
                    default => [$filters['status']],
                };

                $query->whereIn('status', $statuses);
            })
            ->when($filters['accessType'] !== 'all', fn (Builder $query) => $this->applyAccessTypeFilter($query, (string) $filters['accessType']))
            ->when($filters['sdg'] !== 'all', function ($query) use ($filters): void {
                $query->whereJsonContains('sdgs', $filters['sdg']);
            })
            ->when($filters['documentType'] !== 'all', fn (Builder $query) => $this->applyDocumentTypeFilter($query, $filters['documentType']))
            ->latest()
            ->orderByDesc('id');
    }

    private function applyDocumentTypeFilter(Builder $query, string $label): void
    {
        $resolver = app(DocumentTypeResolver::class);
        $type = match ($label) {
            'Terminal Report' => 'terminal-report',
            'Project Accomplishment Report' => 'project-accomplishment',
            'Unclassified' => null,
            default => 'research-study',
        };

        $legacyTypes = array_map('strval', array_keys($this->legacyDocumentTypes[$label] ?? []));

        if ($type !== 'research-study' && $legacyTypes === []) {
            $resolver->constrain($query, $type);

            return;
        }

        $column = $query->getConnection()->getDriverName() === 'mysql' ? 'BINARY file_type' : 'file_type';
        $latestFile = ResearchFile::query()->selectRaw($column)
            ->whereColumn('research_id', 'research.id')
            ->where('status', 'active')->whereNull('archived_at')
            ->whereRaw("$column NOT IN (?, ?, ?)", ['', '0', 'report-highlight-supporting'])
            ->orderByDesc('uploaded_at')->orderByDesc('id')->limit(1);
        $sql = 'COALESCE(('.$latestFile->toSql().'), ?)';
        $bindings = [...$latestFile->getBindings(), ''];

        if ($label === 'Research Study') {
            $legacyTypes = [...$legacyTypes, '', 'research', 'research-study', 'research_document'];
        }

        $filterLegacyFile = fn (Builder $legacy) => $legacy->whereRaw(
            "$sql IN (".implode(', ', array_fill(0, count($legacyTypes), '?')).')',
            [...$bindings, ...$legacyTypes],
        );

        if ($label === 'Research Study') {
            $resolver->constrain($query, $type, $filterLegacyFile);

            return;
        }

        $query->where(function (Builder $matches) use ($type, $resolver, $filterLegacyFile): void {
            if ($type !== 'research-study') {
                $resolver->constrain($matches, $type);
            }

            $matches->orWhere(function (Builder $legacy) use ($resolver, $filterLegacyFile): void {
                $legacy->whereNull('research.document_type');
                $resolver->constrain($legacy, 'research-study', $filterLegacyFile);
            });
        });
    }

    private function lazyFilteredResearch(Request $request, array $filters): LazyCollection
    {
        return $this->filteredResearchQuery($request, $filters)
            ->reorder('id')
            ->lazyById(250);
    }

    private function ensureDashboardLimit(Collection $records): void
    {
        abort_if(
            $records->count() > self::DASHBOARD_RECORD_LIMIT,
            422,
            'More than '.number_format(self::DASHBOARD_RECORD_LIMIT).' research records match. Choose a publication year, category, or another filter to narrow your results.',
        );
    }

    private function filters(Request $request): array
    {
        $options = $this->filterOptions($request);
        $validated = Validator::make($request->query(), [
            'year' => ['sometimes', 'string', Rule::in(['all', ...$options['years']])],
            'documentType' => ['sometimes', 'string', Rule::in(['all', ...$options['documentTypes']])],
            'category' => ['sometimes', 'string', Rule::in(['all', ...$options['categories']])],
            'sdg' => ['sometimes', 'string', Rule::in(['all', ...$options['sdgs']])],
            'status' => ['sometimes', 'string', Rule::in(['all', ...$options['statuses']])],
            'accessType' => ['sometimes', 'string', Rule::in(['all', ...$options['accessTypes']])],
        ])->validate();

        return [
            'year' => $validated['year'] ?? 'all',
            'documentType' => $validated['documentType'] ?? 'all',
            'category' => $validated['category'] ?? 'all',
            'sdg' => $validated['sdg'] ?? 'all',
            'status' => $validated['status'] ?? 'all',
            'accessType' => $validated['accessType'] ?? 'all',
        ];
    }

    private function comparisonTotals(Request $request, array $filters): object
    {
        $matchingResearch = $this->filteredResearchQuery($request, $filters)->reorder()->toBase();

        return $matchingResearch->getConnection()->query()
            ->fromSub($matchingResearch, 'matching_research')
            ->selectRaw('COUNT(*) AS research_count, COALESCE(SUM(downloads), 0) AS downloads, COALESCE(SUM(views_count), 0) AS views, COALESCE(SUM(access_requests_count), 0) AS access_requests')
            ->first();
    }

    private function summaryMetrics(Collection $records, ?object $previousTotals): array
    {
        return [
            $this->metric('total-research', 'Total Research', $records->count(), isset($previousTotals->research_count) ? (int) $previousTotals->research_count : null),
            $this->metric('total-downloads', 'Total Downloads', $records->sum('downloads'), isset($previousTotals->downloads) ? (int) $previousTotals->downloads : null),
            $this->metric('total-views', 'Total Views', $records->sum('views_count'), isset($previousTotals->views) ? (int) $previousTotals->views : null),
            $this->metric('access-requests', 'Access Requests', $this->accessRequestCount($records), isset($previousTotals->access_requests) ? (int) $previousTotals->access_requests : null),
        ];
    }

    private function yearlyPublications(Collection $records): array
    {
        return $records
            ->filter(fn (Research $research) => $research->publication_year !== null)
            ->groupBy('publication_year')
            ->map(fn (Collection $items, int|string $year): array => ['year' => (int) $year, 'count' => $items->count()])
            ->sortBy('year')
            ->values()
            ->all();
    }

    private function categoryDistribution(Collection $records): array
    {
        return $records
            ->groupBy(fn (Research $research): string => filled($research->category) ? $research->category : 'Uncategorized')
            ->map(fn (Collection $items, string $category): array => [
                'category' => $category,
                'count' => $items->count(),
                'color' => self::CATEGORY_COLORS[abs(crc32($category)) % count(self::CATEGORY_COLORS)],
            ])
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    private function sdgContributions(Collection $records): array
    {
        $total = max($records->count(), 1);

        return $records
            ->flatMap(fn (Research $research) => $research->sdgs ?? [])
            ->countBy()
            ->map(fn (int $count, string $sdg): array => [
                'sdg' => $sdg,
                'label' => $sdg,
                'count' => $count,
                'percentage' => (int) round(($count / $total) * 100),
            ])
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    private function mostAccessedResearch(Collection $records): array
    {
        return $records
            ->sortByDesc(fn (Research $research): int => (int) $research->downloads + (int) $research->views_count)
            ->take(8)
            ->map(fn (Research $research): array => [
                'id' => (string) $research->id,
                'title' => $research->title,
                'category' => $research->category ?: 'Uncategorized',
                'year' => $research->publication_year,
                'downloads' => (int) $research->downloads,
                'views' => (int) $research->views_count,
            ])
            ->values()
            ->all();
    }

    private function accessRequestBreakdown(Collection $records): array
    {
        $counts = AccessRequest::query()
            ->whereIn('research_id', $records->pluck('id'))
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'approved' => (int) ($counts['approved'] ?? 0),
            'pending' => (int) ($counts['pending'] ?? 0),
            'denied' => (int) ($counts['denied'] ?? 0),
            'expired' => (int) ($counts['expired'] ?? 0),
            'cancelled' => (int) ($counts['cancelled'] ?? 0),
        ];
    }

    private function downloadActivity(Request $request, Collection $records, bool $includeRecords): array
    {
        $startOfYear = now()->startOfYear();
        $months = collect(range(0, 11))->map(fn (int $offset) => $startOfYear->copy()->addMonths($offset));
        $researchIds = $records->pluck('id');
        $byResearch = $includeRecords
            ? array_fill_keys($researchIds->all(), array_fill(0, 12, 0))
            : [];

        $monthlyTotals = array_fill(0, 12, 0);

        if ($researchIds->isNotEmpty()) {
            $driver = DB::connection()->getDriverName();
            $monthExpression = match ($driver) {
                'sqlite' => "cast(strftime('%m', occurred_at) as integer)",
                'pgsql' => 'extract(month from occurred_at)',
                default => 'month(occurred_at)',
            };

            $counts = ResearchAnalyticsEvent::query()
                ->where('agency_id', $request->user()->agency_id)
                ->whereIn('research_id', $researchIds)
                ->where('event_type', 'download')
                ->where('occurred_at', '>=', $startOfYear)
                ->where('occurred_at', '<', $startOfYear->copy()->addYear())
                ->selectRaw("{$monthExpression} as month_number, count(*) as aggregate")
                ->when($includeRecords, fn (Builder $query) => $query->addSelect('research_id')->groupBy('research_id'))
                ->groupByRaw($monthExpression)
                ->get();

            foreach ($counts as $count) {
                $index = (int) $count->month_number - 1;
                if ($includeRecords) {
                    $byResearch[(string) $count->research_id][$index] = (int) $count->aggregate;
                }
                $monthlyTotals[$index] += (int) $count->aggregate;
            }
        }

        $trends = $months->map(function ($month, int $index) use ($monthlyTotals): array {
            return [
                'month' => $month->format('M'),
                'downloads' => $monthlyTotals[$index],
            ];
        })->all();

        return ['trends' => $trends, 'byResearch' => $byResearch, 'year' => $startOfYear->year];
    }

    private function filterOptions(Request $request): array
    {
        if ($this->cachedFilterOptions !== null) {
            return $this->cachedFilterOptions;
        }

        $years = [];
        $documentTypes = [];
        $categories = [];
        $sdgs = [];
        $accessTypes = [];

        $records = Research::query()
            ->select('id', 'publication_year', 'document_type', 'category', 'sdgs', 'access_level', 'external_url')
            ->where('agency_id', $request->user()->agency_id)
            ->whereNull('archived_at')
            ->whereNull('superseded_by_id')
            ->whereNotIn('status', ['archived', 'superseded'])
            ->with([
                'files' => fn ($query) => $query
                    ->select('id', 'research_id', 'file_type', 'status', 'archived_at', 'uploaded_at')
                    ->whereNull('archived_at')
                    ->where('status', 'active')
                    ->orderByDesc('uploaded_at')
                    ->orderByDesc('id'),
            ])
            ->reorder('id')
            ->lazyById(500);

        foreach ($records as $research) {
            if ($research->publication_year !== null) {
                $years[(string) $research->publication_year] = true;
            }

            $documentTypes[$this->documentType($research)] = true;

            if (filled($research->category)) {
                $categories[(string) $research->category] = true;
            }

            foreach ($research->sdgs ?? [] as $sdg) {
                $sdgs[(string) $sdg] = true;
            }

            $accessTypes[$this->accessType($research->access_level, $research->external_url)] = true;
        }

        $years = array_keys($years);
        rsort($years, SORT_NUMERIC);
        $documentTypes = array_keys($documentTypes);
        sort($documentTypes);
        $categories = array_keys($categories);
        sort($categories);
        $sdgs = array_keys($sdgs);
        sort($sdgs);
        $accessTypes = array_keys($accessTypes);
        sort($accessTypes);

        return $this->cachedFilterOptions = [
            'years' => $years,
            'documentTypes' => $documentTypes,
            'categories' => $categories,
            'sdgs' => $sdgs,
            'statuses' => ['approved', 'pending', 'denied'],
            'accessTypes' => $accessTypes,
        ];
    }

    private function analyticsRecord(Research $research, array $monthlyDownloads): array
    {
        return [
            'id' => (string) $research->id,
            'title' => $research->title,
            'category' => $research->category ?: 'Uncategorized',
            'year' => $research->publication_year,
            'documentType' => $this->documentType($research),
            'sdgs' => $research->sdgs ?? [],
            'status' => $this->analyticsStatus($research->status),
            'accessType' => $this->accessType($research->access_level, $research->external_url),
            'downloads' => (int) $research->downloads,
            'views' => (int) $research->views_count,
            'accessRequests' => (int) $research->access_requests_count,
            'monthlyDownloads' => $monthlyDownloads,
        ];
    }

    private function accessRequestCount(Collection $records): int
    {
        return (int) $records->sum('access_requests_count');
    }

    private function documentType(Research $research): string
    {
        $inspection = app(DocumentTypeResolver::class)->inspect($research);
        $documentType = $inspection['document_type'];

        if ($documentType === 'research-study' && $inspection['source'] === 'legacy-default') {
            $legacyFileType = $research->files
                ->pluck('file_type')
                ->filter()
                ->first(fn (string $type): bool => $type !== 'report-highlight-supporting');

            if (! in_array($legacyFileType, [null, 'research', 'research-study', 'research_document'], true)) {
                $label = str((string) $legacyFileType)->replace(['-', '_'], ' ')->headline()->toString();
                $this->legacyDocumentTypes[$label][$legacyFileType] = true;

                return $label;
            }
        }

        return match ($documentType) {
            'terminal-report' => 'Terminal Report',
            'project-accomplishment' => 'Project Accomplishment Report',
            'research-study' => 'Research Study',
            default => 'Unclassified',
        };
    }

    private function metric(string $id, string $label, int $current, ?int $previous): array
    {
        $trend = $previous === null
            ? 0
            : ($previous > 0 ? (int) round((($current - $previous) / $previous) * 100) : ($current > 0 ? 100 : 0));

        return [
            'id' => $id,
            'label' => $label,
            'value' => $current,
            'trend' => abs($trend),
            'trendDirection' => $trend > 0 ? 'up' : ($trend < 0 ? 'down' : 'neutral'),
        ];
    }

    private function analyticsStatus(string $status): string
    {
        return match ($status) {
            'approved', 'published' => 'approved',
            'rejected' => 'denied',
            default => 'pending',
        };
    }

    private function accessType(?string $accessLevel, ?string $externalUrl = null): string
    {
        if (filled($externalUrl)) {
            return 'external-link';
        }

        return match (strtolower(trim($accessLevel ?? ''))) {
            'public' => 'public',
            'restricted' => 'restricted',
            'embargo', 'embargoed' => 'embargo',
            'external' => 'external-link',
            'request_required' => 'request-access',
            default => 'request-access',
        };
    }

    private function applyAccessTypeFilter(Builder $query, string $accessType): void
    {
        $hasExternalUrl = "TRIM(COALESCE(external_url, '')) <> ''";
        $accessLevel = DB::raw("LOWER(TRIM(COALESCE(access_level, '')))");
        if ($accessType === 'external-link') {
            $query->where(fn (Builder $external) => $external
                ->whereRaw($hasExternalUrl)->orWhere($accessLevel, 'external'));

            return;
        }

        $query->whereRaw("TRIM(COALESCE(external_url, '')) = ''");
        match ($accessType) {
            'embargo' => $query->whereIn($accessLevel, ['embargo', 'embargoed']),
            'request-access' => $query->whereNotIn($accessLevel, ['public', 'restricted', 'embargo', 'embargoed', 'external']),
            default => $query->where($accessLevel, $accessType),
        };
    }
}
