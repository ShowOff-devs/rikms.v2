<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiPagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\AccessRequestResource;
use App\Http\Resources\AuditLogResource;
use App\Http\Resources\NotificationResource;
use App\Http\Resources\ResearchFileResource;
use App\Http\Resources\ResearchResource;
use App\Models\AccessRequest;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Services\AgencyRepositoryQuery;
use App\Support\ApiResponse;
use App\Support\DocumentTypes;
use App\Support\Statuses;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

class AgencyReadController extends Controller
{
    use RespondsWithApiPagination;

    public function dashboard(Request $request): JsonResponse
    {
        $researchQuery = $this->agencyResearchQuery($request);
        $accessRequestQuery = $this->agencyAccessRequestQuery($request);
        $notificationQuery = $this->agencyNotificationQuery($request);

        $statusCounts = (clone $researchQuery)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return ApiResponse::success('Agency dashboard retrieved.', [
            'metrics' => [
                'total_research' => (clone $researchQuery)->count(),
                'published_research' => (clone $researchQuery)->where('status', Statuses::RESEARCH_PUBLISHED)->count(),
                'draft_research' => (clone $researchQuery)->where('status', Statuses::RESEARCH_DRAFT)->count(),
                'submitted_research' => (clone $researchQuery)->where('status', Statuses::RESEARCH_SUBMITTED)->count(),
                'under_review_research' => (clone $researchQuery)->where('status', Statuses::RESEARCH_UNDER_REVIEW)->count(),
                'access_requests' => (clone $accessRequestQuery)->count(),
                'pending_access_requests' => (clone $accessRequestQuery)->where('status', Statuses::ACCESS_REQUEST_PENDING)->count(),
                'notifications' => (clone $notificationQuery)->count(),
                'unread_notifications' => (clone $notificationQuery)->unreadBy($request->user()->id)->count(),
            ],
            'research_status_counts' => $statusCounts,
            'research_by_year' => (clone $researchQuery)
                ->whereNotNull('publication_year')
                ->selectRaw('publication_year, count(*) as aggregate')
                ->groupBy('publication_year')
                ->orderBy('publication_year')
                ->get()
                ->map(fn (Research $record): array => [
                    'year' => (int) $record->publication_year,
                    'count' => (int) $record->aggregate,
                ]),
            'research_by_category' => (clone $researchQuery)
                ->whereNotNull('category')
                ->selectRaw('category, count(*) as aggregate')
                ->groupBy('category')
                ->orderByDesc('aggregate')
                ->limit(8)
                ->get()
                ->map(fn (Research $record): array => [
                    'category' => $record->category,
                    'count' => (int) $record->aggregate,
                ]),
            'recent_research' => ResearchResource::collection(
                (clone $researchQuery)->with([
                    'agency',
                    'latestModerationDecision.reviewer',
                    'reportDetail',
                    'performanceItems',
                    'reportHighlights.files' => fn (Relation $query) => $query
                        ->where('agency_id', $request->user()->agency_id),
                ])->latest()->limit(5)->get(),
            )->resolve($request),
            'recent_activity' => AuditLogResource::collection(
                $this->agencyAuditLogQuery($request)->with(['user', 'agency'])->latest('created_at')->limit(5)->get(),
            )->resolve($request),
        ]);
    }

    public function research(Request $request): JsonResponse
    {
        $query = $this->agencyResearchQuery($request)
            ->with([
                'agency',
                'uploader',
                'latestModerationDecision.reviewer',
                'files' => fn ($query) => $query->where('agency_id', $request->user()->agency_id),
                'reportDetail',
                'performanceItems',
                'reportHighlights.files' => fn ($query) => $query
                    ->where('agency_id', $request->user()->agency_id),
            ])
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', $request->string('status')))
            ->when($request->filled('publication_year'), fn (Builder $query) => $query->where('publication_year', $request->integer('publication_year')))
            ->when($request->filled('access_level'), fn (Builder $query) => $query->where('access_level', $request->string('access_level')))
            ->when($request->filled('keyword'), function (Builder $query) use ($request): void {
                $keyword = '%'.$request->string('keyword')->trim().'%';

                $query->where(function (Builder $query) use ($keyword): void {
                    $query->where('title', 'like', $keyword)
                        ->orWhere('abstract', 'like', $keyword)
                        ->orWhere('category', 'like', $keyword);
                });
            })
            ->orderBy('created_at', $this->sortDirection($request));

        return $this->paginatedResponse(
            'Agency research retrieved.',
            $query->paginate($this->perPage($request)),
            ResearchResource::class,
            $request,
        );
    }

    public function repository(Request $request, AgencyRepositoryQuery $repository): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'document_type' => ['sometimes', Rule::in(DocumentTypes::ALL)],
            'status' => ['sometimes', Rule::in(['draft', 'revision-required', 'pending', 'approved', 'published', 'archived', 'superseded', 'unknown'])],
            'year' => ['sometimes', 'integer'],
            'sdg' => ['sometimes', 'string', 'max:50'],
            'access_type' => ['sometimes', Rule::in(['public', 'restricted', 'request-access', 'embargo', 'external-link'])],
            'category' => ['sometimes', 'string', 'max:120'],
            'sort' => ['sometimes', Rule::in(['newest', 'oldest', 'title-asc', 'title-desc', 'status', 'document-type'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:2147483647'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $agencyId = (int) $request->user()->agency_id;
        $scope = Research::query()->where('research.agency_id', $agencyId)
            ->whereNull('research.archived_at')
            ->whereNotIn('research.status', [Statuses::RESEARCH_ARCHIVED, Statuses::RESEARCH_SUPERSEDED]);
        $rows = $repository->rows(clone $scope, $agencyId);
        $filtered = $repository->filter(clone $rows, $filters);
        $analytics = $repository->summary(clone $filtered, $agencyId);
        $hasFilters = array_diff_key($filters, array_flip(['sort', 'page', 'per_page'])) !== [];
        $perPage = $this->perPage($request);
        $page = min($filters['page'] ?? 1, max(1, (int) ceil($analytics['total'] / $perPage)));
        $pageRows = $repository->sort($filtered, $filters['sort'] ?? 'newest')
            ->orderByDesc('id')->forPage($page, $perPage)->get(['id', 'repository_type']);
        $records = $scope->whereKey($pageRows->pluck('id')->all())
            ->with([
                'agency',
                'latestModerationDecision.reviewer',
                'files' => fn ($query) => $query->where('agency_id', $agencyId),
            ])->get()->keyBy('id');
        $items = $pageRows->map(function ($row) use ($records) {
            $record = $records->get($row->id);
            $record?->setAttribute('repository_type', $row->repository_type);

            return $record;
        })->filter()->values();

        return $this->paginatedResponse('Agency repository retrieved.',
            new LengthAwarePaginator($items, $analytics['total'], $perPage, $page),
            ResearchResource::class, $request, [
                'facets' => $hasFilters ? $repository->summary($rows)['counts'] : $analytics['counts'],
                'analytics' => $analytics,
            ]);
    }

    public function researchShow(Request $request, Research $research): JsonResponse
    {
        if (! $this->canViewAgencyRecord($request, $research->agency_id)) {
            return ApiResponse::error('This research record is outside your agency scope.', [], 403);
        }

        if ($research->archived_at !== null) {
            return ApiResponse::error('This research record is archived.', [], 404);
        }

        return ApiResponse::success(
            'Agency research detail retrieved.',
            (new ResearchResource($research->load([
                'agency',
                'uploader',
                'latestModerationDecision.reviewer',
                'files' => fn ($query) => $query->where('agency_id', $request->user()->agency_id),
                'reportDetail',
                'performanceItems',
                'reportHighlights.files' => fn ($query) => $query
                    ->where('agency_id', $request->user()->agency_id),
            ])))->resolve($request),
        );
    }

    public function accessRequests(Request $request): JsonResponse
    {
        $query = $this->agencyAccessRequestQuery($request)
            ->with([
                'research' => fn ($query) => $query->withTrashed()->with('agency'),
                'requester',
                'reviewer',
                'auditLogs' => fn ($query) => $query->with('user')->whereIn('event', [
                    'access_request.submitted',
                    'access_request.approved',
                    'access_request.denied',
                    'access_request.override_denied',
                    'access_request.audit_reviewed',
                ]),
            ])
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', $request->string('status')))
            ->when($request->filled('research_id'), fn (Builder $query) => $query->where('research_id', $request->integer('research_id')))
            ->orderBy('created_at', $this->sortDirection($request));

        return $this->paginatedResponse(
            'Agency access requests retrieved.',
            $query->paginate($this->perPage($request)),
            AccessRequestResource::class,
            $request,
        );
    }

    public function notifications(Request $request): JsonResponse
    {
        $baseQuery = $this->agencyNotificationQuery($request);
        $counts = [
            'total' => (clone $baseQuery)->count(),
            'unread' => (clone $baseQuery)->unreadBy($request->user()->id)->count(),
            'actionable' => (clone $baseQuery)
                ->whereNotNull('action_url')
                ->where('action_url', '!=', '')
                ->count(),
        ];

        $query = (clone $baseQuery)
            ->with(['userStates' => fn ($query) => $query->where('user_id', $request->user()->id)])
            ->when($request->query('status') === 'read', fn (Builder $query) => $query->readBy($request->user()->id))
            ->when($request->query('status') === 'unread' || $request->boolean('unread'), fn (Builder $query) => $query->unreadBy($request->user()->id))
            ->when($request->filled('category'), fn (Builder $query) => $this->applyNotificationCategoryFilter($query, $request->string('category')->toString()))
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $search = '%'.addcslashes($request->string('search')->trim()->toString(), '%_\\').'%';

                $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', $search)
                        ->orWhere('message', 'like', $search);
                });
            })
            ->orderBy('created_at', $this->sortDirection($request))
            ->orderBy('id', $this->sortDirection($request));

        return $this->paginatedResponse(
            'Agency notifications retrieved.',
            $query->paginate($this->perPage($request)),
            NotificationResource::class,
            $request,
            ['notification_counts' => $counts],
        );
    }

    private function applyNotificationCategoryFilter(Builder $query, string $category): void
    {
        match ($category) {
            'upload' => $query->whereIn('type', [
                'upload',
                'research.created',
                'research.submitted',
                'research.approved',
                'research.approved_published',
                'research.published',
            ]),
            'access-request' => $query->where(function (Builder $query): void {
                $query->where('type', 'like', 'access_request.%')
                    ->orWhere('type', 'like', 'agency_access_request.%')
                    ->orWhere('type', 'access-request');
            }),
            'revision-request' => $query->whereIn('type', [
                'research.revision_requested',
                'research.rejected',
                'research.returned',
            ]),
            'archive' => $query->whereIn('type', ['archive', 'research.archived', 'research.restored']),
            'analytics' => $query->where(function (Builder $query): void {
                $query->where('type', 'analytics')->orWhere('type', 'like', 'analytics.%');
            }),
            'settings' => $query->where(function (Builder $query): void {
                $query->where('type', 'settings')
                    ->orWhere('type', 'like', 'settings.%')
                    ->orWhere('type', 'like', 'security.%');
            }),
            default => $query->whereRaw('1 = 0'),
        };
    }

    public function researchFiles(Request $request): JsonResponse
    {
        $query = $this->agencyResearchFileQuery($request)
            ->with(['research.agency', 'uploader'])
            ->when($request->filled('research_id'), fn (Builder $query) => $query->where('research_id', $request->integer('research_id')))
            ->when($request->filled('file_type'), fn (Builder $query) => $query->where('file_type', $request->string('file_type')))
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', $request->string('status')))
            ->when($request->filled('access_level'), fn (Builder $query) => $query->where('access_level', $request->string('access_level')))
            ->orderBy('created_at', $this->sortDirection($request));

        return $this->paginatedResponse(
            'Agency research files retrieved.',
            $query->paginate($this->perPage($request)),
            ResearchFileResource::class,
            $request,
        );
    }

    private function agencyResearchQuery(Request $request): Builder
    {
        $query = Research::query()
            ->whereNull('archived_at')
            ->where('status', '!=', Statuses::RESEARCH_SUPERSEDED);

        if ($request->user()->isSuperAdmin()) {
            return $query->visibleTo($request->user()->id);
        }

        return $query->where('agency_id', $request->user()->agency_id);
    }

    private function agencyAccessRequestQuery(Request $request): Builder
    {
        $query = AccessRequest::query()->whereNull('archived_at');

        if ($request->user()->isSuperAdmin()) {
            return $query;
        }

        return $query
            ->where('agency_id', $request->user()->agency_id)
            ->whereHas('research', fn (Builder $query) => $query->withTrashed()->where('agency_id', $request->user()->agency_id));
    }

    private function agencyNotificationQuery(Request $request): Builder
    {
        return Notification::query()->forAgencyInbox($request->user());
    }

    private function agencyResearchFileQuery(Request $request): Builder
    {
        $query = ResearchFile::query()->whereNull('archived_at');

        if ($request->user()->isSuperAdmin()) {
            return $query;
        }

        return $query
            ->where('agency_id', $request->user()->agency_id)
            ->whereHas('research', fn (Builder $query) => $query->where('agency_id', $request->user()->agency_id));
    }

    private function agencyAuditLogQuery(Request $request): Builder
    {
        $query = AuditLog::query();

        if ($request->user()->isSuperAdmin()) {
            return $query;
        }

        return $query->where('agency_id', $request->user()->agency_id);
    }

    private function canViewAgencyRecord(Request $request, ?int $agencyId): bool
    {
        return $request->user()->isSuperAdmin()
            || ($agencyId !== null && (int) $agencyId === (int) $request->user()->agency_id);
    }
}
