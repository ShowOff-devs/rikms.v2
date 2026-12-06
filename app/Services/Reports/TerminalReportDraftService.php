<?php

namespace App\Services\Reports;

use App\Models\Research;
use App\Services\Projects\ProjectReportSeriesService;
use App\Support\DocumentTypes;
use Illuminate\Validation\ValidationException;

class TerminalReportDraftService
{
    public function __construct(
        private readonly DocumentTypeResolver $documentTypeResolver,
        private readonly ReportDraftPersistence $draftPersistence,
        private readonly ProjectReportSeriesService $projectReportSeries,
    ) {}

    /** @param array<string, mixed> $validated */
    public function persist(Research $research, array $validated, ?int $actorId = null): void
    {
        if ($this->documentTypeResolver->resolve($research) !== DocumentTypes::TERMINAL_REPORT) {
            throw ValidationException::withMessages([
                'document_type' => ['This draft is not a Terminal Report.'],
            ]);
        }

        $this->draftPersistence->persist($research, $this->withoutPARMonitoring($validated), $actorId);
        $this->projectReportSeries->assertResearchConsistency($research->refresh());
    }

    /**
     * Keep PAR-only monitoring primitives out of the Terminal Report persistence path.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function withoutPARMonitoring(array $validated): array
    {
        unset($validated['par_issues'], $validated['par_corrective_actions'], $validated['par_next_period_activities']);

        if (isset($validated['report_details']) && is_array($validated['report_details'])) {
            foreach ([
                'period_start_date',
                'period_end_date',
                'period_allotted_budget',
                'period_released_amount',
                'period_obligated_amount',
                'period_utilized_amount',
            ] as $field) {
                unset($validated['report_details'][$field]);
            }
        }

        if (isset($validated['performance_items']) && is_array($validated['performance_items'])) {
            $validated['performance_items'] = array_map(function (mixed $item): mixed {
                if (! is_array($item)) {
                    return $item;
                }

                unset(
                    $item['cumulative_target_value'],
                    $item['cumulative_actual_value'],
                    $item['physical_variance'],
                    $item['variance_explanation'],
                );

                return $item;
            }, $validated['performance_items']);
        }

        return $validated;
    }
}
