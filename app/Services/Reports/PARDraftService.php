<?php

namespace App\Services\Reports;

use App\Models\Research;
use App\Services\Projects\ProjectReportSeriesService;
use App\Support\DocumentTypes;
use Illuminate\Validation\ValidationException;

class PARDraftService
{
    public function __construct(
        private readonly DocumentTypeResolver $documentTypeResolver,
        private readonly ReportDraftPersistence $draftPersistence,
        private readonly PARMonitoringPersistence $monitoringPersistence,
        private readonly ProjectReportSeriesService $projectReportSeries,
    ) {}

    /** @param array<string, mixed> $validated */
    public function persist(Research $research, array $validated, ?int $actorId = null): void
    {
        $this->persistDraft($research, $validated, $actorId, true);
    }

    public function persistWithoutVersion(Research $research, array $validated, int $actorId): void
    {
        $this->persistDraft($research, $validated, $actorId, false);
    }

    private function persistDraft(Research $research, array $validated, ?int $actorId, bool $versionDetails): void
    {
        if ($this->documentTypeResolver->resolve($research) !== DocumentTypes::PROJECT_ACCOMPLISHMENT) {
            throw ValidationException::withMessages([
                'document_type' => ['This draft is not a Project Accomplishment Report.'],
            ]);
        }

        $this->draftPersistence->persist($research, $validated, $actorId, $versionDetails);
        $this->monitoringPersistence->persist($research, $validated);
        $this->projectReportSeries->assertResearchConsistency($research->refresh());
    }

    /** Compare persisted, normalized values, including row identity and sort order. */
    public function snapshot(Research $research): array
    {
        $detail = $research->reportDetail()->first();
        $sections = ['report_details' => $detail ? collect($detail->getAttributes())
            ->except(['id', 'research_id', 'draft_version', 'created_at', 'updated_at'])->all() : null];

        foreach (['performanceItems', 'reportHighlights', 'parIssues', 'parCorrectiveActions', 'parNextPeriodActivities'] as $relation) {
            $sections[$relation] = $research->{$relation}()->reorder('id')->get()
                ->map(fn ($row): array => collect($row->getAttributes())
                    ->except(['research_id', 'created_at', 'updated_at'])->all())
                ->all();
        }

        return $sections;
    }
}
