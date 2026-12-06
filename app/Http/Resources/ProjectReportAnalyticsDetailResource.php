<?php

namespace App\Http\Resources;

use App\Services\Analytics\Decimal;
use App\Services\Analytics\ReportAnalyticsAssembler;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectReportAnalyticsDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $analytics = app(ReportAnalyticsAssembler::class)->assemble($this->resource);
        $detail = $this->resource->reportDetail;

        return [
            'research_id' => $this->resource->id,
            'title' => $this->resource->title,
            'report_type' => $analytics['report_type'],
            'agency' => $this->whenLoaded('agency', fn (): array => [
                'id' => $this->resource->agency?->id,
                'name' => $this->resource->agency?->name,
                'short_name' => $this->resource->agency?->short_name,
            ]),
            'publication_year' => $this->resource->publication_year,
            'reporting_period' => $detail?->reporting_period,
            'workflow_status' => $this->resource->status,
            'submitted_at' => $this->resource->submitted_at?->toISOString(),
            'approved_at' => $this->resource->approved_at?->toISOString(),
            'project_context' => $this->projectContext(),
            'project_start_date' => $detail?->project_start_date?->toDateString(),
            'project_end_date' => $detail?->project_end_date?->toDateString(),
            'financial_as_of_date' => $detail?->financial_as_of_date?->toDateString(),
            'period_start_date' => $detail?->period_start_date?->toDateString(),
            'period_end_date' => $detail?->period_end_date?->toDateString(),
            'completeness' => $analytics['completeness'],
            'budget' => $analytics['budget'],
            'accomplishment' => $analytics['accomplishment'],
            'performance_items' => $this->resource->performanceItems
                ->map(fn ($item): array => [
                    'id' => $item->id,
                    'project_name' => $item->project_name,
                    'target_value' => $item->target_value,
                    'actual_value' => $item->actual_value,
                    'target_numeric_value' => $item->target_numeric_value,
                    'actual_numeric_value' => $item->actual_numeric_value,
                    'unit' => $item->unit,
                    'cumulative_target_value' => $item->cumulative_target_value,
                    'cumulative_actual_value' => $item->cumulative_actual_value,
                    'physical_variance' => $item->physical_variance,
                    'variance_explanation' => $item->variance_explanation,
                    'accomplishment_percentage' => $item->accomplishment_percentage,
                    'project_status' => $item->project_status,
                    'remarks' => $item->remarks,
                    'sort_order' => (int) $item->sort_order,
                ])
                ->values(),
            'par_monitoring' => $analytics['report_type'] === 'project-accomplishment'
                ? $this->parMonitoring($detail)
                : null,
            'can_edit' => $request->user()?->can('updateAgencyDraft', $this->resource) === true,
        ];
    }

    /** @return array<string, mixed> */
    private function parMonitoring(mixed $detail): array
    {
        return [
            'period_financial' => [
                'allotted_amount' => $detail?->period_allotted_budget,
                'released_amount' => $detail?->period_released_amount,
                'obligated_amount' => $detail?->period_obligated_amount,
                'utilized_amount' => $detail?->period_utilized_amount,
                'utilization_percentage' => Decimal::percentage(
                    $detail?->period_utilized_amount,
                    $detail?->period_released_amount,
                ),
            ],
            'cumulative_financial' => [
                'allotted_amount' => $detail?->allotted_budget,
                'released_amount' => $detail?->released_amount,
                'obligated_amount' => $detail?->obligated_amount,
                'utilized_amount' => $detail?->utilized_amount,
                'utilization_percentage' => Decimal::percentage(
                    $detail?->utilized_amount,
                    $detail?->released_amount,
                ),
            ],
            'issues' => $this->resource->parIssues->map(fn ($issue): array => [
                'id' => $issue->id,
                'description' => $issue->description,
                'impact' => $issue->impact,
                'status' => $issue->status,
            ])->values(),
            'corrective_actions' => $this->resource->parCorrectiveActions->map(fn ($action): array => [
                'id' => $action->id,
                'issue_id' => $action->par_issue_id,
                'description' => $action->description,
                'owner' => $action->owner,
                'due_date' => $action->due_date?->toDateString(),
                'status' => $action->status,
                'is_overdue' => $action->status !== 'completed'
                    && $action->due_date?->isBefore(today()),
            ])->values(),
            'next_period_activities' => $this->resource->parNextPeriodActivities->map(fn ($activity): array => [
                'id' => $activity->id,
                'activity' => $activity->activity,
                'target_value' => $activity->target_value,
                'target_unit' => $activity->target_unit,
                'due_date' => $activity->due_date?->toDateString(),
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function projectContext(): array
    {
        $series = $this->resource->projectReportSeries;
        $project = $series?->project;

        return [
            'association_status' => $series ? 'associated' : 'legacy_unassociated',
            'series_id' => $series?->id,
            'project_id' => $project?->id,
            'project_code' => $project?->project_code,
            'project_title' => $project?->title,
            'reporting_year' => $series?->reporting_year ?? $this->resource->publication_year,
            'reporting_period' => $series?->reporting_period ?? $this->resource->reportDetail?->reporting_period,
            'revision_number' => (int) ($this->resource->revision_number ?? 1),
        ];
    }
}
