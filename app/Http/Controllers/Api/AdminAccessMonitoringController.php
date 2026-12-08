<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiPagination;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AccessMonitoringFilterRequest;
use App\Http\Resources\AccessRequestResource;
use App\Http\Resources\AuditLogResource;
use App\Models\AccessRequest;
use App\Models\AuditLog;
use App\Services\AccessRequestEmailNotificationService;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\CsvExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminAccessMonitoringController extends Controller
{
    use RespondsWithApiPagination;

    private const REQUEST_DATE = 'coalesce(access_requests.requested_at, access_requests.created_at)';

    private const AGENCY_NAME = "coalesce(nullif(monitor_agency.short_name, ''), monitor_agency.name)";

    private function monitoringRelations(): array
    {
        return [
            'requester', 'reviewer', 'auditLogs.user',
            'agency' => fn ($query) => $query->withTrashed(),
            'research' => fn ($query) => $query->withTrashed()->with(['agency' => fn ($query) => $query->withTrashed()]),
        ];
    }

    public function __construct(private readonly AccessRequestEmailNotificationService $emailNotifications) {}

    public function index(AccessMonitoringFilterRequest $request): JsonResponse
    {
        $query = $this->filteredQuery($request);

        $summaryQuery = clone $query;
        $summary = [
            'total' => (clone $summaryQuery)->count(),
            'pending' => (clone $summaryQuery)->where('access_requests.status', 'pending')->count(),
            'approved' => (clone $summaryQuery)->where('access_requests.status', 'approved')->count(),
            'denied' => (clone $summaryQuery)->where('access_requests.status', 'denied')->count(),
        ];
        $requestsByAgency = (clone $query)
            ->toBase()
            ->reorder()
            ->select([])
            ->selectRaw('coalesce('.self::AGENCY_NAME.", 'Unassigned') as agency, count(*) as aggregate")
            ->groupBy('monitor_agency.id', 'monitor_agency.short_name', 'monitor_agency.name')
            ->orderByDesc('aggregate')
            ->get()
            ->map(fn ($row): array => ['agency' => $row->agency, 'count' => (int) $row->aggregate])
            ->all();

        $paginator = $query->with($this->monitoringRelations())->paginate($this->perPage($request));

        return ApiResponse::success(
            'Admin access monitoring retrieved.',
            AccessRequestResource::collection($paginator->getCollection())->resolve($request),
            [
                'summary' => $summary,
                'requests_by_agency' => $requestsByAgency,
                'filter_options' => $this->filterOptions(),
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                ],
            ],
        );
    }

    public function show(Request $request, AccessRequest $accessRequest): JsonResponse
    {
        $accessRequest->load($this->monitoringRelations());

        return ApiResponse::success(
            'Admin access request retrieved.',
            (new AccessRequestResource($accessRequest))->resolve($request),
        );
    }

    public function markReviewed(Request $request, AccessRequest $accessRequest): JsonResponse
    {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $accessRequest = DB::transaction(function () use ($request, $validated, $accessRequest): AccessRequest {
            $accessRequest = AccessRequest::query()->lockForUpdate()->findOrFail($accessRequest->id);

            if (! in_array($accessRequest->status, ['approved', 'denied'], true)) {
                abort(409, 'Only decided access requests can be audited.');
            }

            $alreadyReviewed = AuditLog::query()
                ->where('auditable_type', $accessRequest->getMorphClass())
                ->where('auditable_id', $accessRequest->id)
                ->where('event', 'access_request.audit_reviewed')
                ->exists();

            if ($alreadyReviewed) {
                abort(409, 'This access request decision has already been audited.');
            }

            $this->writeAudit($request, 'access_request.audit_reviewed', $accessRequest, null, [
                'audit_status' => 'reviewed',
            ], ['notes' => $validated['notes'] ?? null]);

            return $accessRequest;
        });

        return ApiResponse::success(
            'Access request audit marked reviewed.',
            (new AccessRequestResource($accessRequest->load($this->monitoringRelations())))->resolve($request),
        );
    }

    public function overrideDeny(Request $request, AccessRequest $accessRequest): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $accessRequest = DB::transaction(function () use ($request, $validated, $accessRequest): AccessRequest {
            $accessRequest = AccessRequest::query()->lockForUpdate()->findOrFail($accessRequest->id);

            if ($accessRequest->status !== 'approved') {
                abort(409, 'Only approved access requests can be overridden and denied.');
            }

            $fields = [
                'status', 'reviewed_by', 'reviewed_at', 'review_notes', 'public_denial_reason',
                'internal_review_notes', 'access_expires_at', 'access_token_hash',
                'access_token_generated_at', 'access_token_last_used_at', 'access_revoked_at',
            ];
            $oldValues = $accessRequest->only($fields);

            $accessRequest->forceFill([
                'status' => 'denied',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'review_notes' => null,
                'public_denial_reason' => $validated['reason'],
                'internal_review_notes' => null,
                'access_expires_at' => null,
                'access_token_hash' => null,
                'access_token_generated_at' => null,
                'access_token_last_used_at' => null,
                'access_revoked_at' => now(),
            ])->save();

            $this->writeAudit(
                $request,
                'access_request.override_denied',
                $accessRequest,
                $oldValues,
                $accessRequest->only($fields),
                ['reason' => $validated['reason']],
            );

            return $accessRequest;
        });
        $emailNotification = $this->emailNotifications->queueDecisionNotificationAfterCommit(
            $accessRequest->fresh()->loadMissing(['research.agency', 'requester', 'agency']),
            'denied',
        );

        return ApiResponse::success(
            'Access request decision overridden.',
            (new AccessRequestResource($accessRequest->load($this->monitoringRelations())))->resolve($request),
            ['email_notification' => $emailNotification->status],
        );
    }

    public function events(Request $request): JsonResponse
    {
        $query = AuditLog::query()
            ->with(['user', 'agency'])
            ->where(function (Builder $query): void {
                $query->where('auditable_type', (new AccessRequest)->getMorphClass())
                    ->orWhere('event', 'like', 'access_request.%');
            })
            ->orderBy('created_at', $this->sortDirection($request));

        return $this->paginatedResponse(
            'Access monitoring events retrieved.',
            $query->paginate($this->perPage($request)),
            AuditLogResource::class,
            $request,
        );
    }

    public function export(AccessMonitoringFilterRequest $request): StreamedResponse
    {
        $fileName = 'access-monitoring-'.now()->format('Y-m-d').'.csv';
        $query = $this->filteredQuery($request)
            ->addSelect('monitor_research.title as export_research')
            ->selectRaw(self::AGENCY_NAME.' as export_agency');

        AuditLogger::record(
            $request,
            'access_monitoring.exported',
            null,
            null,
            null,
            $request->query(),
        );

        return response()->streamDownload(function () use ($query): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['ID', 'Research', 'Agency', 'Requester Email', 'Status', 'Requested At', 'Reviewed At']);

            $query
                ->chunk(200, function ($accessRequests) use ($handle): void {
                    foreach ($accessRequests as $accessRequest) {
                        fputcsv($handle, CsvExport::row([
                            $accessRequest->id,
                            $accessRequest->export_research,
                            $accessRequest->export_agency,
                            $accessRequest->requester_email,
                            $accessRequest->status,
                            $accessRequest->requested_at?->toDateTimeString() ?: $accessRequest->created_at?->toDateTimeString(),
                            $accessRequest->reviewed_at?->toDateTimeString(),
                        ]));
                    }
                });

            fclose($handle);
        }, $fileName, ['Content-Type' => 'text/csv']);
    }

    private function filteredQuery(Request $request): Builder
    {
        $agency = $request->query('agency_id', $request->query('agency'));
        $timezone = $request->query('timezone', config('app.timezone'));
        $dateBoundary = fn (string $field) => Carbon::createFromFormat('!Y-m-d', $request->query($field), $timezone);

        return $this->monitorQuery()
            ->when($agency !== null && $agency !== '' && $agency !== 'all', function (Builder $query) use ($agency): void {
                $query->where(function (Builder $query) use ($agency): void {
                    if (is_numeric($agency)) {
                        $query->where('monitor_agency.id', (int) $agency);

                        return;
                    }

                    $query->where('monitor_agency.name', $agency)->orWhere('monitor_agency.short_name', $agency);
                });
            })
            ->when($request->filled('status'), fn (Builder $query) => $query->where('access_requests.status', $request->string('status')))
            ->when($request->filled('statuses'), fn (Builder $query) => $query->whereIn('access_requests.status', array_map('trim', explode(',', $request->query('statuses')))))
            ->when($request->filled('decision_status'), fn (Builder $query) => $query->where('access_requests.status', $request->string('decision_status')))
            ->when($request->filled('research_id'), fn (Builder $query) => $query->where('access_requests.research_id', $request->integer('research_id')))
            ->when($request->filled('requester_email'), fn (Builder $query) => $query->where('requester_email', 'like', '%'.$request->string('requester_email')->trim().'%'))
            ->when($request->filled('organization'), fn (Builder $query) => $query->where('requester_affiliation', $request->string('organization')))
            ->when($request->filled('access_level'), fn (Builder $query) => $query->where('monitor_research.access_level', $request->string('access_level')))
            ->when($request->filled('date_from'), fn (Builder $query) => $query->whereRaw(self::REQUEST_DATE.' >= ?', [$dateBoundary('date_from')->setTimezone(config('app.timezone'))]))
            ->when($request->filled('date_to'), fn (Builder $query) => $query->whereRaw(self::REQUEST_DATE.' < ?', [$dateBoundary('date_to')->addDay()->setTimezone(config('app.timezone'))]))
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $keywords = preg_split('/\s+/', $request->string('search')->trim()->toString()) ?: [];

                foreach ($keywords as $value) {
                    $keyword = '%'.$value.'%';
                    $query->where(function (Builder $query) use ($keyword): void {
                        $query->where('requester_name', 'like', $keyword)
                            ->orWhere('requester_email', 'like', $keyword)
                            ->orWhere('requester_affiliation', 'like', $keyword)
                            ->orWhere('monitor_research.title', 'like', $keyword)
                            ->orWhere('monitor_agency.name', 'like', $keyword)
                            ->orWhere('monitor_agency.short_name', 'like', $keyword);
                    });
                }
            })
            ->orderByRaw(self::REQUEST_DATE.' '.$this->sortDirection($request))
            ->orderBy('access_requests.id', $this->sortDirection($request));
    }

    private function monitorQuery(): Builder
    {
        return AccessRequest::query()
            ->select('access_requests.*')
            ->leftJoin('research as monitor_research', 'monitor_research.id', '=', 'access_requests.research_id')
            ->leftJoin('agencies as monitor_agency', 'monitor_agency.id', '=', DB::raw('coalesce(access_requests.agency_id, monitor_research.agency_id)'));
    }

    private function filterOptions(): array
    {
        $query = $this->monitorQuery()->toBase();

        return [
            'agencies' => (clone $query)
                ->whereNotNull('monitor_agency.id')
                ->select([])
                ->selectRaw(self::AGENCY_NAME.' as agency_name')
                ->distinct()
                ->orderBy('agency_name')
                ->pluck('agency_name')
                ->all(),
            'organizations' => $query
                ->select('requester_affiliation')
                ->whereNotNull('requester_affiliation')
                ->distinct()
                ->orderBy('requester_affiliation')
                ->pluck('requester_affiliation')
                ->filter()
                ->values()
                ->all(),
        ];
    }

    private function writeAudit(Request $request, string $event, AccessRequest $accessRequest, ?array $oldValues, ?array $newValues, ?array $metadata = null): void
    {
        AuditLog::query()->create([
            'user_id' => $request->user()?->id,
            'agency_id' => $request->user()?->agency_id,
            'event' => $event,
            'auditable_type' => $accessRequest->getMorphClass(),
            'auditable_id' => $accessRequest->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
