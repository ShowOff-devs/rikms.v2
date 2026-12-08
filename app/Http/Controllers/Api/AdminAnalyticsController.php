<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccessRequest;
use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Research;
use App\Models\ResearchAnalyticsEvent;
use App\Models\ResearchFile;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Services\AdminResearchFilters;
use App\Services\Reports\DocumentTypeResolver;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\CsvExport;
use App\Support\DocumentTypes;
use Carbon\CarbonInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class AdminAnalyticsController extends Controller
{
    private const REQUEST_DATE = 'coalesce(requested_at, created_at)';

    private const FILE_DOCUMENT_TYPE = "coalesce(nullif(file_type, ''), nullif(extension, ''), nullif(mime_type, ''))";

    private const EXPORT_SECTIONS = [
        'metrics' => ['Summary Metrics', ['label' => 'Metric', 'value' => 'Value']],
        'uploadTrends' => ['Research Upload Trends', ['year' => 'Year', 'count' => 'Records']],
        'researchByAgency' => ['Research by Agency', ['agency' => 'Agency', 'count' => 'Records']],
        'researchByCategory' => ['Research by Category', ['category' => 'Category', 'count' => 'Records']],
        'sdgContribution' => ['SDG Contribution', ['sdg' => 'SDG', 'count' => 'Records']],
        'mostAccessedResearch' => ['Most Accessed Research', ['title' => 'Title', 'agency' => 'Agency', 'year' => 'Publication Year', 'views' => 'Views', 'downloads' => 'Downloads']],
        'accessRequestStatus' => ['Access Request Status', ['approved' => 'Approved', 'pending' => 'Pending', 'denied' => 'Denied']],
        'platformUsageActivity' => ['Platform Usage Activity', ['period' => 'Period', 'repositoryViews' => 'Views', 'downloads' => 'Downloads', 'accessRequests' => 'Access Requests']],
    ];

    private const EXPORT_FILTERS = ['agency', 'publicationYear', 'researchCategory', 'sdg', 'documentType', 'accessType', 'status'];

    public function overview(Request $request): JsonResponse
    {
        $this->validateAnalyticsRange($request);

        return ApiResponse::success('Admin analytics overview retrieved.', $this->analyticsPayload($request));
    }

    public function research(Request $request): JsonResponse
    {
        $this->validateAnalyticsRange($request);

        return ApiResponse::success('Research analytics retrieved.', [
            'uploadTrends' => $this->researchUploadTrends($request),
            'researchByAgency' => $this->researchByAgency($request),
            'researchByCategory' => $this->researchByCategory($request),
            'sdgContribution' => $this->sdgContribution($request),
            'mostAccessedResearch' => $this->mostAccessedResearch($request),
        ]);
    }

    public function accessRequests(Request $request): JsonResponse
    {
        $this->validateAnalyticsRange($request);

        return ApiResponse::success('Access request analytics retrieved.', [
            'accessRequestStatus' => $this->accessRequestStatus($this->accessRequestCounts($request)),
        ]);
    }

    public function agencies(Request $request): JsonResponse
    {
        $this->validateAnalyticsRange($request);

        return ApiResponse::success('Agency analytics retrieved.', [
            'total' => Agency::query()->count(),
            'active' => Agency::query()->where('status', 'active')->count(),
            'researchByAgency' => $this->researchByAgency($request),
        ]);
    }

    public function security(Request $request): JsonResponse
    {
        return ApiResponse::success('Security analytics retrieved.', [
            'eventsBySeverity' => SecurityEvent::query()
                ->selectRaw('severity, count(*) as aggregate')
                ->groupBy('severity')
                ->pluck('aggregate', 'severity'),
            'unresolved' => SecurityEvent::query()->whereNull('resolved_at')->count(),
            'auditEventCounts' => AuditLog::query()
                ->selectRaw('event, count(*) as aggregate')
                ->groupBy('event')
                ->orderByDesc('aggregate')
                ->limit(10)
                ->pluck('aggregate', 'event'),
        ]);
    }

    public function exportOverview(Request $request): Response
    {
        $this->validateAnalyticsRange($request);
        $validated = $request->validate([
            'format' => ['required', 'in:csv,pdf'],
            'sections' => ['sometimes', 'required', 'array', 'min:1'],
            'sections.*' => ['required', 'string', 'distinct', 'in:'.implode(',', array_keys(self::EXPORT_SECTIONS))],
            ...array_fill_keys(self::EXPORT_FILTERS, ['nullable', 'string']),
        ]);
        $format = $validated['format'];
        $sections = $validated['sections'] ?? array_keys(self::EXPORT_SECTIONS);
        $filters = array_filter($request->only(['date_range', 'start_date', 'end_date', ...self::EXPORT_FILTERS]));
        $payload = $this->analyticsPayload($request->duplicate(query: $filters), includeFilterOptions: false);
        $tables = [];

        foreach ($sections as $section) {
            [$title, $columns] = self::EXPORT_SECTIONS[$section];
            $records = $section === 'accessRequestStatus' ? [$payload[$section]] : $payload[$section];
            $tables[] = [
                'title' => $title,
                'headings' => array_values($columns),
                'rows' => array_map(fn (array $record): array => array_map(
                    fn (string $column) => $record[$column],
                    array_keys($columns),
                ), $records),
            ];
        }

        $filename = 'rikms-system-analytics-'.now()->toDateString().'.'.$format;
        AuditLogger::record($request, 'report.exported', null, null, null, [
            'report' => 'system-analytics', 'format' => $format, 'filters' => $filters, 'sections' => $sections,
        ]);

        if (is_numeric($filters['agency'] ?? null)) {
            $agency = Agency::query()->find((int) $filters['agency'], ['name', 'short_name']);
            if ($agency) {
                $filters['agency'] = $this->agencyLabel($agency);
            }
        }

        if ($format === 'csv') {
            return response()->streamDownload(function () use ($tables, $filters): void {
                $handle = fopen('php://output', 'w');
                fputcsv($handle, ['RIKMS System Analytics'], escape: '');
                foreach ($filters as $key => $value) {
                    fputcsv($handle, CsvExport::row([str($key)->headline()->toString(), $value]), escape: '');
                }
                foreach ($tables as $table) {
                    fputcsv($handle, [], escape: '');
                    fputcsv($handle, [$table['title']], escape: '');
                    fputcsv($handle, $table['headings'], escape: '');
                    foreach ($table['rows'] as $row) {
                        fputcsv($handle, CsvExport::row($row), escape: '');
                    }
                }
                fclose($handle);
            }, $filename, ['Content-Type' => 'text/csv']);
        }

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('reports.admin.system-analytics', compact('tables', 'filters'))->render());
        $pdf->setPaper('a4');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function export(Request $request, string $report): Response
    {
        abort_unless(in_array($report, ['research', 'access-requests', 'moderation', 'security'], true), 404);
        abort_if($report === 'security' && ! $request->user()->hasPermission('security.view'), 403, 'Security report access is required.');

        $format = $request->string('format', 'csv')->lower()->toString();
        abort_unless(in_array($format, ['csv', 'pdf'], true), 422, 'Unsupported report format.');

        if ($report === 'research') {
            $this->validateAnalyticsRange($request);
        }

        AuditLogger::record(
            $request,
            'report.exported',
            null,
            null,
            null,
            ['report' => $report, 'format' => $format, 'filters' => $request->query()],
        );

        if ($format === 'pdf') {
            return $this->pdfExport($request, $report);
        }

        $securityEvents = $report === 'security'
            ? $this->securityExportQuery($request)
            : null;

        return response()->streamDownload(function () use ($report, $request, $securityEvents): void {
            $handle = fopen('php://output', 'w');

            if ($report === 'security') {
                fputcsv($handle, ['ID', 'Type', 'Severity', 'Acknowledged At', 'Resolved At', 'Created At']);
                $securityEvents?->orderByDesc('created_at')->chunk(200, function ($events) use ($handle): void {
                    foreach ($events as $event) {
                        fputcsv($handle, CsvExport::row([$event->id, $event->event_type, $event->severity, $event->acknowledged_at, $event->resolved_at, $event->created_at]));
                    }
                });
            } elseif ($report === 'access-requests') {
                fputcsv($handle, ['ID', 'Research ID', 'Requester Email', 'Status', 'Created At']);
                AccessRequest::query()->orderByDesc('created_at')->chunk(200, function ($requests) use ($handle): void {
                    foreach ($requests as $accessRequest) {
                        fputcsv($handle, CsvExport::row([$accessRequest->id, $accessRequest->research_id, $accessRequest->requester_email, $accessRequest->status, $accessRequest->created_at]));
                    }
                });
            } else {
                fputcsv($handle, ['ID', 'Title', 'Agency ID', 'Status', 'Publication Year', 'Downloads']);
                $this->researchExportQuery($request, $report === 'moderation')->orderByDesc('created_at')->chunk(200, function ($records) use ($handle): void {
                    foreach ($records as $research) {
                        fputcsv($handle, CsvExport::row([$research->id, $research->title, $research->agency_id, $research->status, $research->publication_year, $research->downloads]));
                    }
                });
            }

            fclose($handle);
        }, 'rikms-'.$report.'-report-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    private function pdfExport(Request $request, string $report): Response
    {
        abort_unless($report === 'research', 422, 'PDF export is currently available for research reports only.');

        $records = $this->researchExportQuery($request, $report === 'moderation')
            ->with('agency:id,name')
            ->orderByDesc('created_at')
            ->get();
        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);

        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('reports.admin.research', [
            'records' => $records,
            'generatedAt' => now(),
            'filters' => $request->only(['date_range', 'start_date', 'end_date', 'search', 'agency', 'publicationYear', 'researchCategory', 'sdg', 'documentType', 'status']),
        ])->render());
        $pdf->setPaper('a4', 'landscape');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="rikms-research-report-'.now()->format('Y-m-d').'.pdf"',
        ]);
    }

    private function securityExportQuery(Request $request): Builder
    {
        $query = SecurityEvent::query();

        return match ($request->query('date_range')) {
            'last-7-days' => $query->where('created_at', '>=', now()->subDays(7)->startOfDay()),
            'last-30-days' => $query->where('created_at', '>=', now()->subDays(30)->startOfDay()),
            'this-month' => $query->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()]),
            'this-year' => $query->whereBetween('created_at', [now()->startOfYear(), now()->endOfYear()]),
            'custom' => $query
                ->when($request->date('start_date'), fn (Builder $query, $date) => $query->where('created_at', '>=', $date->startOfDay()))
                ->when($request->date('end_date'), fn (Builder $query, $date) => $query->where('created_at', '<=', $date->endOfDay())),
            default => $query,
        };
    }

    private function researchExportQuery(Request $request, bool $moderation = false): Builder
    {
        $query = $moderation
            ? app(AdminResearchFilters::class)->apply(Research::query(), $request->duplicate(query: [
                ...$request->query(),
                'moderation' => true,
            ]))
            : $this->matchingResearch($request);

        if ($request->filled('statuses')) {
            $statuses = collect(explode(',', $request->string('statuses')->toString()))
                ->map(fn (string $status): string => trim($status))
                ->filter()
                ->all();

            $query->whereIn('status', $statuses);
        }

        if (! $moderation) {
            return $this->withinAnalyticsRange($query, $request, 'research.created_at');
        }

        return match ($request->query('date_range')) {
            'last-7-days' => $query->where('created_at', '>=', now()->subDays(7)->startOfDay()),
            'last-30-days' => $query->where('created_at', '>=', now()->subDays(30)->startOfDay()),
            'this-month' => $query->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()]),
            'this-year' => $query->whereBetween('created_at', [now()->startOfYear(), now()->endOfYear()]),
            'custom' => $query
                ->when($request->date('start_date'), fn (Builder $query, $date) => $query->where('created_at', '>=', $date->startOfDay()))
                ->when($request->date('end_date'), fn (Builder $query, $date) => $query->where('created_at', '<=', $date->endOfDay())),
            default => $query,
        };
    }

    private function analyticsPayload(Request $request, bool $includeFilterOptions = true): array
    {
        $records = $this->researchQuery($request);
        $agencyIds = (clone $records)->whereNotNull('agency_id')->select('agency_id');
        $recordTotals = (clone $records)
            ->selectRaw('count(*) as records, count(distinct agency_id) as agencies, sum(downloads) as downloads')
            ->first();
        $bounded = $this->hasAnalyticsRange($request);
        $eventCounts = $this->activityEvents($request)
            ->whereIn('event_type', $bounded ? ['view', 'download'] : ['view'])
            ->selectRaw('event_type, count(*) as aggregate')
            ->groupBy('event_type')
            ->pluck('aggregate', 'event_type');
        $requestCounts = $this->accessRequestCounts($request);
        $files = ResearchFile::query()
            ->whereIn('research_id', $this->matchingResearch($request)->select('research.id'))
            ->where('status', '!=', 'deleted')->whereNull('archived_at');
        $this->withinAnalyticsRange($files, $request, DB::raw('coalesce(uploaded_at, created_at)'));

        return [
            'metrics' => [
                ['id' => 'total-records', 'label' => 'Total Research Records', 'value' => (int) $recordTotals->records, 'icon' => 'database'],
                ['id' => 'participating-agencies', 'label' => 'Total Participating Agencies', 'value' => (int) $recordTotals->agencies, 'icon' => 'building'],
                ['id' => 'downloads', 'label' => 'Total Downloads', 'value' => $bounded
                    ? (int) ($eventCounts['download'] ?? 0)
                    : (int) $recordTotals->downloads, 'icon' => 'download'],
                ['id' => 'views', 'label' => 'Total Views', 'value' => (int) ($eventCounts['view'] ?? 0), 'icon' => 'eye'],
                ['id' => 'access-requests', 'label' => 'Total Access Requests', 'value' => (int) array_sum($requestCounts), 'icon' => 'file'],
                ['id' => 'agency-admins', 'label' => 'Active Agency Admin Users', 'value' => User::query()->where('status', 'active')->where(function (Builder $query): void {
                    $query->where('role', 'agency_admin')->orWhereHas('roles', fn (Builder $query) => $query->where('slug', 'agency_admin'));
                })->whereIn('agency_id', $agencyIds)->count(), 'icon' => 'users'],
                ['id' => 'uploads', 'label' => 'Uploaded Files', 'value' => $files->count(), 'icon' => 'file'],
            ],
            'uploadTrends' => $this->researchUploadTrends($request),
            'researchByAgency' => $this->researchByAgency($request),
            'researchByCategory' => $this->researchByCategory($request),
            'sdgContribution' => $this->sdgContribution($request),
            'mostAccessedResearch' => $this->mostAccessedResearch($request),
            'accessRequestStatus' => $this->accessRequestStatus($requestCounts),
            'platformUsageActivity' => $this->platformUsageActivity($request),
            ...($includeFilterOptions ? ['filterOptions' => $this->filterOptions()] : []),
        ];
    }

    private function researchUploadTrends(Request $request): array
    {
        return $this->researchQuery($request)
            ->whereNotNull('research.created_at')
            ->selectRaw('substr(research.created_at, 1, 4) as upload_year, count(*) as aggregate')
            ->groupBy('upload_year')
            ->orderBy('upload_year')
            ->get()
            ->map(fn (Research $research): array => ['year' => (int) $research->upload_year, 'count' => (int) $research->aggregate])
            ->all();
    }

    private function researchByAgency(Request $request): array
    {
        $counts = $this->researchQuery($request)
            ->whereNotNull('agency_id')
            ->selectRaw('agency_id, count(*) as research_count')
            ->groupBy('agency_id');

        return Agency::query()
            ->joinSub($counts, 'agency_research', 'agencies.id', '=', 'agency_research.agency_id')
            ->orderByDesc('research_count')
            ->orderBy('agencies.id')
            ->limit(12)
            ->get(['agencies.name', 'agencies.short_name', 'agency_research.research_count'])
            ->map(fn (Agency $agency): array => ['agency' => $this->agencyLabel($agency), 'count' => (int) $agency->research_count])
            ->all();
    }

    private function researchByCategory(Request $request): array
    {
        $colors = ['#1e3a8a', '#047857', '#b45309', '#7c3aed', '#be123c', '#0f766e'];

        return $this->researchQuery($request)
            ->selectRaw("coalesce(category, 'Uncategorized') as category_name, count(*) as aggregate")
            ->groupBy('category_name')
            ->orderByDesc('aggregate')
            ->get()
            ->values()
            ->map(fn ($row, int $index): array => [
                'category' => $row->category_name,
                'count' => (int) $row->aggregate,
                'color' => $colors[$index % count($colors)],
            ])
            ->all();
    }

    private function sdgContribution(Request $request): array
    {
        $counts = [];

        $this->researchQuery($request)
            ->whereNotNull('sdgs')
            ->select(['id', 'sdgs'])
            ->chunkById(200, function ($records) use (&$counts): void {
                foreach ($records as $record) {
                    foreach (($record->sdgs ?? []) as $sdg) {
                        $key = is_array($sdg) ? ($sdg['sdg'] ?? $sdg['value'] ?? null) : $sdg;

                        if (! $key) {
                            continue;
                        }

                        $counts[$key] = ($counts[$key] ?? 0) + 1;
                    }
                }
            });

        $max = max($counts ?: [0]);

        return collect($counts)
            ->map(fn (int $count, string $sdg): array => [
                'sdg' => $sdg,
                'label' => $sdg,
                'count' => $count,
                'percentage' => $max > 0 ? (int) round(($count / $max) * 100) : 0,
            ])
            ->values()
            ->all();
    }

    private function mostAccessedResearch(Request $request): array
    {
        $bounded = $this->hasAnalyticsRange($request);
        $activity = $this->activityEvents($request)
            ->whereIn('event_type', $bounded ? ['view', 'download'] : ['view'])
            ->selectRaw("research_id, sum(case when event_type = 'view' then 1 else 0 end) as views_count,
                sum(case when event_type = 'download' then 1 else 0 end) as period_downloads_count")
            ->groupBy('research_id');

        return $this->matchingResearch($request)
            ->with('agency:id,name,short_name')
            ->joinSub($activity, 'activity', 'research.id', '=', 'activity.research_id', $bounded ? 'inner' : 'left')
            ->select(['research.id', 'research.title', 'research.agency_id', 'research.publication_year', 'research.downloads'])
            ->selectRaw('coalesce(activity.views_count, 0) as views_count, activity.period_downloads_count')
            ->orderByDesc($bounded ? 'period_downloads_count' : 'downloads')
            ->orderByDesc('views_count')
            ->orderBy('research.id')
            ->limit(10)
            ->get()
            ->map(fn (Research $research): array => [
                'id' => (string) $research->id,
                'title' => $research->title,
                'agency' => $research->agency ? $this->agencyLabel($research->agency) : 'Unassigned',
                'year' => (int) ($research->publication_year ?: 0),
                'views' => (int) $research->views_count,
                'downloads' => (int) ($bounded ? $research->period_downloads_count : $research->downloads),
            ])
            ->all();
    }

    private function accessRequestCounts(Request $request): array
    {
        return $this->activityAccessRequests($request)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->all();
    }

    private function accessRequestStatus(array $counts): array
    {
        return [
            'approved' => (int) ($counts['approved'] ?? 0),
            'pending' => (int) ($counts['pending'] ?? 0),
            'denied' => (int) ($counts['denied'] ?? 0),
        ];
    }

    private function platformUsageActivity(Request $request): array
    {
        [$start, $end] = $this->analyticsRange($request);
        $lastMonth = ($end ?? now())->copy()->startOfMonth();
        $firstMonth = ($start ?? $lastMonth->copy()->subMonths(11))->copy()->startOfMonth();
        $events = $this->activityEvents($request)
            ->whereIn('event_type', ['view', 'download'])
            ->whereBetween('occurred_at', [$firstMonth, $lastMonth->copy()->endOfMonth()])
            ->selectRaw('substr(occurred_at, 1, 7) as period, event_type, count(*) as aggregate')
            ->groupBy('period', 'event_type')->get()->groupBy('period');
        $accessRequests = $this->activityAccessRequests($request)
            ->whereBetween(DB::raw(self::REQUEST_DATE), [$firstMonth, $lastMonth->copy()->endOfMonth()])
            ->selectRaw('substr('.self::REQUEST_DATE.', 1, 7) as period, count(*) as aggregate')
            ->groupBy('period')->pluck('aggregate', 'period');

        $activity = [];
        for ($month = $firstMonth; $month <= $lastMonth; $month = $month->copy()->addMonth()) {
            $key = $month->format('Y-m');
            $monthlyEvents = $events->get($key, collect())->pluck('aggregate', 'event_type');
            $activity[] = [
                'month' => $month->format('M'),
                'period' => $key,
                'repositoryViews' => (int) $monthlyEvents->get('view', 0),
                'downloads' => (int) $monthlyEvents->get('download', 0),
                'accessRequests' => (int) $accessRequests->get($key, 0),
            ];
        }

        return $activity;
    }

    private function filterOptions(): array
    {
        return [
            'agencies' => Agency::query()
                ->get(['id', 'name', 'short_name'])
                ->map(fn (Agency $agency): array => ['value' => (string) $agency->id, 'label' => $this->agencyLabel($agency)])
                ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()->all(),
            'publicationYears' => Research::query()->whereNotNull('publication_year')->distinct()->orderByDesc('publication_year')->pluck('publication_year')->map(fn ($year): string => (string) $year)->all(),
            'researchCategories' => Research::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category')->all(),
            'sdgs' => $this->sdgFilterOptions(),
            'documentTypes' => $this->documentTypeFilterOptions(),
            'accessTypes' => Research::query()->distinct()->orderBy('access_level')->pluck('access_level')->filter()->values()->all(),
            'statuses' => Research::query()->distinct()->orderBy('status')->pluck('status')->filter()->values()->all(),
        ];
    }

    private function agencyLabel(Agency $agency): string
    {
        $shortName = trim($agency->short_name ?? '');

        return $shortName !== '' ? $shortName : $agency->name;
    }

    private function researchQuery(Request $request): Builder
    {
        return $this->withinAnalyticsRange($this->matchingResearch($request), $request, 'research.created_at');
    }

    private function matchingResearch(Request $request): Builder
    {
        return $this->applyResearchFilters(Research::query(), $request);
    }

    private function applyResearchFilters(Builder $query, Request $request): Builder
    {
        $agency = $request->query('agency');
        $year = $request->query('publicationYear', $request->query('year'));
        $category = $request->query('researchCategory', $request->query('category'));

        return $query
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $keywords = preg_split('/\s+/', $request->string('search')->trim()->toString()) ?: [];

                foreach ($keywords as $value) {
                    $keyword = '%'.$value.'%';
                    $query->where(function (Builder $query) use ($keyword): void {
                        $query->where('title', 'like', $keyword)
                            ->orWhere('abstract', 'like', $keyword)
                            ->orWhere('authors', 'like', $keyword)
                            ->orWhere('category', 'like', $keyword)
                            ->orWhereHas('agency', fn (Builder $query) => $query->where('short_name', 'like', $keyword)->orWhere('name', 'like', $keyword));
                    });
                }
            })
            ->when($agency !== null && $agency !== '' && $agency !== 'all', function (Builder $query) use ($agency): void {
                if (is_numeric($agency)) {
                    $query->where('agency_id', (int) $agency);

                    return;
                }

                $query->whereHas('agency', fn (Builder $query) => $query->where('short_name', $agency)->orWhere('name', $agency));
            })
            ->when($year !== null && $year !== '' && $year !== 'all', fn (Builder $query) => $query->where('publication_year', (int) $year))
            ->when($category !== null && $category !== '' && $category !== 'all', fn (Builder $query) => $query->where('category', $category))
            ->when($request->filled('sdg'), fn (Builder $query) => $query->whereJsonContains('sdgs', $request->string('sdg')->toString()))
            ->when($request->filled('documentType'), fn (Builder $query) => $this->applyResearchDocumentTypeFilter($query, $request->string('documentType')->toString()))
            ->when($request->filled('accessType'), fn (Builder $query) => $query->where('access_level', $request->string('accessType')))
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', str_replace('-', '_', $request->string('status')->toString())))
            ->when($request->filled('moderation_status'), function (Builder $query) use ($request): void {
                $statuses = match ($request->string('moderation_status')->toString()) {
                    'pending-review' => ['submitted'],
                    'needs-review' => ['under_review'],
                    'flagged' => ['rejected'],
                    'resolved' => ['approved'],
                    default => [],
                };

                if ($statuses !== []) {
                    $query->whereIn('status', $statuses);
                }
            })
            ->when($request->filled('issue_type'), fn (Builder $query) => $this->applyModerationIssueTypeFilter($query, $request->string('issue_type')->toString()));
    }

    private function applyModerationIssueTypeFilter(Builder $query, string $issueType): void
    {
        if ($issueType === 'incomplete_metadata') {
            $query->where(function (Builder $query): void {
                $query->where(function (Builder $query): void {
                    $query->where('status', 'rejected')
                        ->whereHas('latestModerationDecision', fn (Builder $query) => $query->where('issue_type', 'incomplete_metadata'));
                })->orWhere(function (Builder $query): void {
                    $query->where('status', '!=', 'rejected')
                        ->where(function (Builder $query): void {
                            $query->whereNull('abstract')->orWhere('abstract', '')
                                ->orWhereNull('publication_year')
                                ->orWhereNull('category')->orWhere('category', '')
                                ->orWhereNull('authors')->orWhere('authors', '[]')
                                ->orWhereNull('keywords')->orWhere('keywords', '[]');
                        });
                });
            });

            return;
        }

        if ($issueType === 'other_manual_review') {
            $query->where(function (Builder $query): void {
                $query->where(function (Builder $query): void {
                    $query->where('status', 'rejected')
                        ->whereHas('latestModerationDecision', fn (Builder $query) => $query->where('issue_type', 'other_manual_review'));
                })->orWhere(function (Builder $query): void {
                    $query->where('status', '!=', 'rejected')
                        ->whereNotNull('abstract')->where('abstract', '!=', '')
                        ->whereNotNull('publication_year')
                        ->whereNotNull('category')->where('category', '!=', '')
                        ->whereNotNull('authors')->where('authors', '!=', '[]')
                        ->whereNotNull('keywords')->where('keywords', '!=', '[]');
                });
            });

            return;
        }

        $query->where('status', 'rejected')
            ->whereHas('latestModerationDecision', fn (Builder $query) => $query->where('issue_type', $issueType));
    }

    private function applyResearchDocumentTypeFilter(Builder $query, string $documentType): void
    {
        if (in_array($documentType, DocumentTypes::ALL, true)) {
            app(DocumentTypeResolver::class)->constrain($query, $documentType);

            return;
        }

        $query->whereHas('files', fn (Builder $files) => $this->availableFiles($files)
            ->whereRaw(self::FILE_DOCUMENT_TYPE.' = ?', [$documentType]));
    }

    private function documentTypeFilterOptions(): array
    {
        $fileTypes = $this->availableFiles(ResearchFile::query())
            ->whereHas('research')
            ->selectRaw(self::FILE_DOCUMENT_TYPE.' as document_type')
            ->distinct()
            ->pluck('document_type')
            ->filter()
            ->diff(DocumentTypes::ALL);

        $canonicalTypes = collect(DocumentTypes::ALL)->filter(function (string $type): bool {
            $research = Research::query();
            $this->applyResearchDocumentTypeFilter($research, $type);

            return $research->exists();
        });

        return $fileTypes->concat($canonicalTypes)->sort()->values()->all();
    }

    private function availableFiles(Builder $query): Builder
    {
        return $query->where('status', '!=', 'deleted')->whereNull('archived_at');
    }

    private function activityEvents(Request $request): Builder
    {
        $query = ResearchAnalyticsEvent::query()
            ->whereIn('research_id', $this->matchingResearch($request)->select('research.id'));

        return $this->withinAnalyticsRange($query, $request, 'occurred_at');
    }

    private function activityAccessRequests(Request $request): Builder
    {
        $query = AccessRequest::query()
            ->whereIn('research_id', $this->matchingResearch($request)->select('research.id'));

        return $this->withinAnalyticsRange($query, $request, DB::raw(self::REQUEST_DATE));
    }

    private function validateAnalyticsRange(Request $request): void
    {
        $request->validate([
            'date_range' => ['nullable', 'in:all-time,last-7-days,last-30-days,this-month,this-year,custom'],
            'start_date' => ['nullable', 'required_if:date_range,custom', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'required_if:date_range,custom', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);
    }

    private function hasAnalyticsRange(Request $request): bool
    {
        return $request->filled('date_range') && $request->query('date_range') !== 'all-time';
    }

    /** @return array{?CarbonInterface, ?CarbonInterface} */
    private function analyticsRange(Request $request): array
    {
        $today = now()->toImmutable();
        $end = $today->endOfDay();

        return match ($request->query('date_range')) {
            'last-7-days' => [$today->subDays(6)->startOfDay(), $end],
            'last-30-days' => [$today->subDays(29)->startOfDay(), $end],
            'this-month' => [$today->startOfMonth(), $end],
            'this-year' => [$today->startOfYear(), $end],
            'custom' => [$request->date('start_date')?->startOfDay(), $request->date('end_date')?->endOfDay()],
            default => [null, null],
        };
    }

    private function withinAnalyticsRange(Builder $query, Request $request, string|Expression $column): Builder
    {
        [$start, $end] = $this->analyticsRange($request);

        return $query
            ->when($start, fn (Builder $query) => $query->where($column, '>=', $start))
            ->when($end, fn (Builder $query) => $query->where($column, '<=', $end));
    }

    private function sdgFilterOptions(): array
    {
        $sdgs = [];

        Research::query()
            ->whereNotNull('sdgs')
            ->select(['id', 'sdgs'])
            ->chunkById(200, function ($records) use (&$sdgs): void {
                foreach ($records as $record) {
                    foreach (($record->sdgs ?? []) as $sdg) {
                        $key = is_array($sdg) ? ($sdg['sdg'] ?? $sdg['value'] ?? null) : $sdg;

                        if (is_string($key) && trim($key) !== '') {
                            $sdgs[$key] = ['value' => $key, 'label' => $key];
                        }
                    }
                }
            });

        ksort($sdgs);

        return array_values($sdgs);
    }
}
