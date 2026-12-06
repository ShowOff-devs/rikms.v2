<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiPagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\ResearchResource;
use App\Models\ArchiveRecord;
use App\Models\AuditLog;
use App\Models\Research;
use App\Services\Reports\DocumentTypeResolver;
use App\Services\RequiredAuditWriter;
use App\Support\ApiResponse;
use App\Support\DocumentTypes;
use App\Support\Statuses;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AgencyArchiveController extends Controller
{
    use RespondsWithApiPagination;

    public function __construct(private readonly RequiredAuditWriter $auditWriter) {}

    public function research(Request $request): JsonResponse
    {
        $filters = $request->validate([
            ...$this->paginationRules(),
            'keyword' => ['sometimes', 'nullable', 'string', 'max:200'],
            'sort' => ['sometimes', Rule::in(['asc', 'desc'])],
            'document_type' => ['sometimes', Rule::in([...DocumentTypes::ALL, 'unclassified'])],
            'year' => ['sometimes', 'integer', 'min:1000', 'max:9999'],
            'recent_days' => ['sometimes', 'integer', Rule::in([7, 30])],
        ]);
        $agencyId = $request->user()->agency_id;
        $base = Research::query()->where('agency_id', $agencyId)->whereNotNull('archived_at');
        $now = now();
        $years = (clone $base)->selectRaw('SUBSTR(archived_at, 1, 4) AS archive_year')
            ->distinct()->orderByDesc('archive_year')->pluck('archive_year')->map(fn ($year) => (int) $year);
        $query = (clone $base)
            ->with([
                'agency',
                'uploader',
                'archivedBy',
                'openArchiveRecords.archivedBy',
                'documentTypeFiles:id,research_id,file_type',
            ])
            ->when(filled($filters['keyword'] ?? null), function (Builder $query) use ($filters): void {
                $keyword = '%'.trim($filters['keyword']).'%';

                $query->where(function (Builder $query) use ($keyword): void {
                    $query->where('title', 'like', $keyword)
                        ->orWhere('abstract', 'like', $keyword)
                        ->orWhere('authors', 'like', $keyword)
                        ->orWhereHas('archivedBy', fn (Builder $actor) => $actor->where('name', 'like', $keyword))
                        ->orWhere('archive_reason', 'like', $keyword);
                });
            })
            ->when(isset($filters['year']), fn (Builder $query) => $query->whereYear('archived_at', $filters['year']))
            ->when(isset($filters['recent_days']), fn (Builder $query) => $query->whereBetween(
                'archived_at', [$now->copy()->subDays((int) $filters['recent_days']), $now],
            ))
            ->orderBy('archived_at', $this->sortDirection($request))
            ->orderBy('id', $this->sortDirection($request));

        if (isset($filters['document_type'])) {
            app(DocumentTypeResolver::class)->constrain(
                $query, $filters['document_type'] === 'unclassified' ? null : $filters['document_type'],
            );
        }

        return $this->paginatedResponse(
            'Agency archived research retrieved.',
            $query->paginate((int) ($filters['per_page'] ?? 25)),
            ResearchResource::class,
            $request,
            [
                'years' => $years,
                'summary' => [
                    'total_archived' => (clone $base)->count(),
                    'recently_archived' => (clone $base)->whereBetween('archived_at', [$now->copy()->subDays(7), $now])->count(),
                    'restored' => $this->activityQuery($request)->where('audit_logs.event', 'agency.research.restored')->count(),
                ],
            ],
        );
    }

    public function activity(Request $request): JsonResponse
    {
        $filters = $request->validate($this->paginationRules());
        $page = $this->activityQuery($request)
            ->select('audit_logs.id', 'audit_logs.event', 'audit_logs.created_at', 'research.title')
            ->addSelect(['actor_name' => DB::table('users')->select('name')
                ->whereColumn('users.id', 'audit_logs.user_id')
                ->whereColumn('users.agency_id', 'audit_logs.agency_id')
                ->where('users.role', 'agency_admin')->whereNull('users.deleted_at')->limit(1)])
            ->orderByDesc('audit_logs.created_at')->orderByDesc('audit_logs.id')
            ->paginate((int) ($filters['per_page'] ?? 25));

        return ApiResponse::success('Agency archive activity retrieved.', $page->getCollection()->map(fn (AuditLog $event) => [
            'id' => $event->id,
            'event' => $event->event,
            'title' => $event->title,
            'actor_name' => $event->actor_name,
            'occurred_at' => $event->created_at?->toISOString(),
            'scope' => 'agency',
            'outcome' => 'completed',
        ]), [
            'pagination' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
        ]);
    }

    private function activityQuery(Request $request): Builder
    {
        return AuditLog::query()
            ->join('research', 'research.id', '=', 'audit_logs.auditable_id')
            ->where('audit_logs.auditable_type', (new Research)->getMorphClass())
            ->where('audit_logs.agency_id', $request->user()->agency_id)
            ->whereColumn('research.agency_id', 'audit_logs.agency_id')
            ->whereIn('audit_logs.event', ['agency.research.archived', 'agency.research.restored', 'agency.research.deleted']);
    }

    private function paginationRules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:2147483647'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function archiveResearch(Request $request, Research $research): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $reason = $validated['reason'] ?? 'Archived by agency administrator.';

        $research = DB::transaction(function () use ($request, $research, $reason): Research {
            $lockedResearch = Research::query()->whereKey($research->id)->lockForUpdate()->firstOrFail();

            abort_unless(
                $request->user()?->can('archiveAgencyResearch', $lockedResearch),
                403,
                'This research record cannot be archived by the agency.',
            );

            abort_if(
                $this->openArchiveRecords($lockedResearch)->isNotEmpty(),
                409,
                'This research record already has active archive history.',
            );

            $oldValues = $lockedResearch->only(['status', 'archived_at', 'archived_by', 'archive_reason']);

            ArchiveRecord::create([
                'archivable_type' => $lockedResearch->getMorphClass(),
                'archivable_id' => $lockedResearch->id,
                'archived_by' => $request->user()->id,
                'reason' => $reason,
                'metadata' => [
                    'previous_status' => $lockedResearch->status,
                    'scope' => 'agency',
                    'agency_id' => (int) $lockedResearch->agency_id,
                ],
                'archived_at' => now(),
            ]);

            $lockedResearch->update([
                'status' => Statuses::RESEARCH_ARCHIVED,
                'archived_at' => now(),
                'archived_by' => $request->user()->id,
                'archive_reason' => $reason,
            ]);

            $this->auditWriter->record(
                $request,
                'agency.research.archived',
                $lockedResearch,
                $oldValues,
                $lockedResearch->fresh()->only(['status', 'archived_at', 'archived_by', 'archive_reason']),
            );

            return $lockedResearch;
        }, 3);

        return ApiResponse::success(
            'Agency research archived.',
            (new ResearchResource($research->refresh()->load(['agency', 'uploader', 'archivedBy'])))->resolve($request),
        );
    }

    public function restoreResearch(Request $request, Research $research): JsonResponse
    {
        try {
            $research = DB::transaction(function () use ($request, $research): Research {
                $lockedResearch = Research::query()->whereKey($research->id)->lockForUpdate()->firstOrFail();
                $archiveRecord = $this->authoritativeOpenArchiveRecord($lockedResearch);

                abort_unless(
                    $request->user()?->can('restoreAgencyArchive', [$lockedResearch, $archiveRecord]),
                    403,
                    'This archive is controlled by system moderation or has invalid authority metadata.',
                );

                $previousStatus = (string) $archiveRecord->metadata['previous_status'];
                $oldValues = $lockedResearch->only(['status', 'archived_at', 'archived_by', 'archive_reason', 'restored_at', 'restored_by']);

                $lockedResearch->update([
                    'status' => $previousStatus,
                    'archived_at' => null,
                    'archived_by' => null,
                    'archive_reason' => null,
                    'restored_at' => now(),
                    'restored_by' => $request->user()->id,
                ]);

                $archiveRecord->update([
                    'restored_by' => $request->user()->id,
                    'restored_at' => now(),
                ]);

                $this->auditWriter->record(
                    $request,
                    'agency.research.restored',
                    $lockedResearch,
                    $oldValues,
                    $lockedResearch->fresh()->only(['status', 'archived_at', 'archived_by', 'archive_reason', 'restored_at', 'restored_by']),
                );

                return $lockedResearch;
            }, 3);
        } catch (QueryException $exception) {
            if (! $this->isActiveRevisionConflict($exception)) {
                throw $exception;
            }

            return ApiResponse::error(
                'This archived revision cannot be restored because another active revision already exists.',
                ['conflict' => ['Reload the research record before choosing which revision to keep.']],
                409,
            );
        }

        return ApiResponse::success(
            'Agency research restored.',
            (new ResearchResource($research->refresh()->load(['agency', 'uploader', 'restoredBy'])))->resolve($request),
        );
    }

    public function destroyResearch(Request $request, Research $research): JsonResponse
    {
        $responseData = DB::transaction(function () use ($request, $research): array {
            $lockedResearch = Research::query()->whereKey($research->id)->lockForUpdate()->firstOrFail();
            $archiveRecord = $this->authoritativeOpenArchiveRecord($lockedResearch);

            abort_unless(
                $request->user()?->can('deleteAgencyArchive', [$lockedResearch, $archiveRecord]),
                403,
                'This archive is controlled by system moderation or has invalid authority metadata.',
            );

            $oldValues = $lockedResearch->only(['status', 'archived_at', 'archived_by', 'archive_reason', 'deleted_at']);
            $responseData = (new ResearchResource($lockedResearch->load(['agency', 'uploader', 'archivedBy'])))->resolve($request);

            $lockedResearch->delete();

            $this->auditWriter->record(
                $request,
                'agency.research.deleted',
                $lockedResearch,
                $oldValues,
                ['deleted_at' => $lockedResearch->deleted_at?->toISOString() ?? now()->toISOString()],
                [
                    'archive_record_id' => $archiveRecord->id,
                    'physical_files_deleted' => false,
                ],
            );

            return $responseData;
        }, 3);

        return ApiResponse::success('Archived research deleted.', $responseData);
    }

    private function authoritativeOpenArchiveRecord(Research $research): ArchiveRecord
    {
        $records = $this->openArchiveRecords($research);

        abort_unless(
            $records->count() === 1,
            403,
            'Archive authority is missing or ambiguous.',
        );

        return $records->first();
    }

    private function openArchiveRecords(Research $research)
    {
        return ArchiveRecord::query()
            ->where('archivable_type', $research->getMorphClass())
            ->where('archivable_id', $research->id)
            ->whereNull('restored_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function isActiveRevisionConflict(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $message = mb_strtolower($exception->getMessage());

        return in_array($sqlState, ['23000', '23505', '19'], true)
            && (
                str_contains($message, 'research_active_revision_parent_unique')
                || str_contains($message, 'active_revision_parent_id')
            );
    }
}
