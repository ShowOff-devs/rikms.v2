<?php

namespace App\Http\Resources;

use App\Services\Reports\DocumentTypeResolver;
use App\Support\DocumentTypes;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ResearchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $documentType = app(DocumentTypeResolver::class)->resolve($this->resource);
        $data = [
            'id' => $this->id,
            'slug' => $this->slug,
            'agency_id' => $this->agency_id,
            'revision_parent_id' => $this->revision_parent_id,
            'superseded_by_id' => $this->superseded_by_id,
            'revision_number' => (int) ($this->revision_number ?? 1),
            'title' => $this->title,
            'abstract' => $this->abstract,
            'authors' => $this->authors ?? [],
            'publication_year' => $this->publication_year,
            'category' => $this->category,
            'sdgs' => $this->sdgs ?? [],
            'keywords' => $this->keywords ?? [],
            'public_metadata' => $this->public_metadata ?? [],
            'public_metadata_fields' => $this->public_metadata_fields ?? [],
            'status' => $this->status,
            'moderation_issue_type' => $this->whenLoaded(
                'latestModerationDecision',
                fn (): ?string => $this->latestModerationDecision?->issue_type,
            ),
            'moderation_decision_status' => $this->whenLoaded(
                'latestModerationDecision',
                fn (): ?string => $this->latestModerationDecision?->status,
            ),
            'moderation_note' => $this->whenLoaded(
                'latestModerationDecision',
                fn (): ?string => $this->latestModerationDecision?->status === 'flagged'
                    && (! $request->user()?->canAccessAdminPortal() || $request->user()?->adminAccessScope() !== 'system')
                        ? 'This record is being reviewed for a possible duplicate.'
                        : $this->latestModerationDecision?->remarks,
            ),
            'moderated_at' => $this->whenLoaded(
                'latestModerationDecision',
                fn (): ?string => $this->latestModerationDecision?->reviewed_at?->toISOString(),
            ),
            'moderation_reviewer_name' => $this->whenLoaded(
                'latestModerationDecision',
                fn (): ?string => $this->latestModerationDecision?->relationLoaded('reviewer')
                    ? $this->latestModerationDecision?->reviewer?->name
                    : null,
            ),
            'revision_required' => $this->status === 'rejected',
            'capabilities' => [
                'can_update' => $request->user()?->can('updateAgencyDraft', $this->resource) ?? false,
                'can_submit' => $request->user()?->can('submit', $this->resource) ?? false,
                'can_archive' => $request->user()?->can('archiveAgencyResearch', $this->resource) ?? false,
                'can_create_revision' => $request->user()?->can('createRevision', $this->resource) ?? false,
            ],
            'archive_capabilities' => $this->whenLoaded('openArchiveRecords', function () use ($request): array {
                $archiveRecord = $this->openArchiveRecords->count() === 1
                    ? $this->openArchiveRecords->first()
                    : null;

                return [
                    'can_restore' => $archiveRecord !== null
                        && ($request->user()?->can('restoreAgencyArchive', [$this->resource, $archiveRecord]) ?? false),
                    'can_delete' => $archiveRecord !== null
                        && ($request->user()?->can('deleteAgencyArchive', [$this->resource, $archiveRecord]) ?? false),
                ];
            }),
            'access_level' => $this->access_level,
            'downloads' => (int) $this->downloads,
            'views' => (int) ($this->views_count ?? 0),
            'document_type' => $documentType,
            'repository_type' => $this->whenHas('repository_type'),
            'embargo_until' => $this->embargo_until?->toDateString(),
            'external_url' => $this->external_url,
            'research_owner_name' => $this->research_owner_name,
            'research_owner_email' => $this->research_owner_email,
            'notify_owner_access_requests' => (bool) $this->notify_owner_access_requests,
            'notify_owner_research_inquiries' => (bool) $this->notify_owner_research_inquiries,
            'send_owner_copy_to_admin' => (bool) $this->send_owner_copy_to_admin,
            'submitted_at' => $this->submitted_at?->toISOString(),
            'approved_at' => $this->approved_at?->toISOString(),
            'published_at' => $this->published_at?->toISOString(),
            'archived_at' => $this->archived_at?->toISOString(),
            'archived_by' => $this->archived_by,
            'archive_reason' => $this->archive_reason,
            'restored_at' => $this->restored_at?->toISOString(),
            'restored_by' => $this->restored_by,
            'agency' => new AgencyResource($this->whenLoaded('agency')),
            'uploader' => new UserResource($this->whenLoaded('uploader')),
            'archived_by_user' => new UserResource($this->whenLoaded('archivedBy')),
            'restored_by_user' => new UserResource($this->whenLoaded('restoredBy')),
            'files' => ResearchFileResource::collection($this->whenLoaded('files')),
            'report_detail' => new ResearchReportDetailResource($this->whenLoaded('reportDetail')),
            'performance_items' => ResearchPerformanceItemResource::collection($this->whenLoaded('performanceItems')),
            'report_highlights' => ResearchReportHighlightResource::collection($this->whenLoaded('reportHighlights')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];

        if ($documentType === DocumentTypes::PROJECT_ACCOMPLISHMENT) {
            $viewer = $request->user();
            if ($viewer?->isActive() && $viewer->isAgencyAdmin() && $this->agency_id !== null
                && (int) $viewer->agency_id === (int) $this->agency_id) {
                $data['par_supplementary_metadata'] = $this->par_supplementary_metadata ?? [];
            }

            $detail = $this->relationLoaded('reportDetail') ? $this->reportDetail : null;
            $data['par_monitoring'] = [
                'period_start_date' => $detail?->period_start_date?->toDateString(),
                'period_end_date' => $detail?->period_end_date?->toDateString(),
                'period_allotted_budget' => $detail?->period_allotted_budget,
                'period_released_amount' => $detail?->period_released_amount,
                'period_obligated_amount' => $detail?->period_obligated_amount,
                'period_utilized_amount' => $detail?->period_utilized_amount,
                'performance_items' => $this->relationLoaded('performanceItems') ? $this->performanceItems->map(fn ($item): array => [
                    'id' => $item->id,
                    'cumulative_target_value' => $item->cumulative_target_value,
                    'cumulative_actual_value' => $item->cumulative_actual_value,
                    'physical_variance' => $item->physical_variance,
                    'variance_explanation' => $item->variance_explanation,
                ])->values() : [],
                'issues' => $this->relationLoaded('parIssues') ? $this->parIssues->map(fn ($item): array => [
                    'id' => $item->id,
                    'description' => $item->description,
                    'impact' => $item->impact,
                    'status' => $item->status,
                    'sort_order' => (int) $item->sort_order,
                ])->values() : [],
                'corrective_actions' => $this->relationLoaded('parCorrectiveActions') ? $this->parCorrectiveActions->map(fn ($item): array => [
                    'id' => $item->id,
                    'par_issue_id' => $item->par_issue_id,
                    'description' => $item->description,
                    'owner' => $item->owner,
                    'due_date' => $item->due_date?->toDateString(),
                    'status' => $item->status,
                    'sort_order' => (int) $item->sort_order,
                ])->values() : [],
                'next_period_activities' => $this->relationLoaded('parNextPeriodActivities') ? $this->parNextPeriodActivities->map(fn ($item): array => [
                    'id' => $item->id,
                    'activity' => $item->activity,
                    'target_value' => $item->target_value,
                    'target_unit' => $item->target_unit,
                    'due_date' => $item->due_date?->toDateString(),
                    'sort_order' => (int) $item->sort_order,
                ])->values() : [],
            ];
        }

        return $data;
    }
}
