<?php

namespace App\Services\Reports;

use App\Exceptions\AuthoritativeMainPdfException;
use App\Models\Research;
use App\Services\AuthoritativeMainPdfSelector;
use App\Support\DocumentTypes;

class PARSubmissionValidator extends AbstractReportSubmissionValidator
{
    public function __construct(
        DocumentTypeResolver $documentTypeResolver,
        private readonly AuthoritativeMainPdfSelector $mainPdf,
    ) {
        parent::__construct($documentTypeResolver);
    }

    protected function hasMainDocument(Research $research, string $reportType): bool
    {
        try {
            $this->mainPdf->select($research, (int) $research->agency_id, true);

            return true;
        } catch (AuthoritativeMainPdfException) {
            return false;
        }
    }

    public function validate(Research $research): void
    {
        $this->assertDocumentType($research, DocumentTypes::PROJECT_ACCOMPLISHMENT);
        $this->validateCommon(
            $research,
            DocumentTypes::PROJECT_ACCOMPLISHMENT,
            array_merge_recursive(
                $this->reportingPeriodErrors($research),
                $this->monitoringErrors($research),
            ),
        );
    }

    /** @return array<string, list<string>> */
    private function reportingPeriodErrors(Research $research): array
    {
        $research->loadMissing('reportDetail');

        return in_array($research->reportDetail?->reporting_period, ['Q1', 'Q2', 'Q3', 'Q4', 'Annual'], true)
            ? []
            : ['sections.details.reportingPeriod' => ['PAR reporting period must be Q1, Q2, Q3, Q4, or Annual.']];
    }

    /** @return array<string, list<string>> */
    private function monitoringErrors(Research $research): array
    {
        $research->loadMissing(['reportDetail', 'performanceItems', 'parIssues', 'parCorrectiveActions', 'parNextPeriodActivities']);
        $errors = [];
        $detail = $research->reportDetail;

        $periodFields = [
            'period_allotted_budget' => 'periodAllocatedBudget',
            'period_released_amount' => 'periodReleasedAmount',
            'period_obligated_amount' => 'periodObligatedAmount',
            'period_utilized_amount' => 'periodUsedBudget',
        ];
        $hasPeriodFinancials = collect(array_keys($periodFields))->contains(
            fn (string $field): bool => $detail?->{$field} !== null,
        );

        foreach ($periodFields as $field => $frontend) {
            if ($hasPeriodFinancials && $detail?->{$field} === null) {
                $errors['sections.financials.'.$frontend][] = 'This period financial amount is required.';
            }
        }

        if ($detail) {
            $periodAllotted = $this->number($detail->period_allotted_budget);
            $periodReleased = $this->number($detail->period_released_amount);
            $periodObligated = $this->number($detail->period_obligated_amount);
            $periodUsed = $this->number($detail->period_utilized_amount);

            if ($periodReleased !== null && $periodAllotted !== null && $periodReleased > $periodAllotted) {
                $errors['sections.financials.periodReleasedAmount'][] = 'Period released amount cannot exceed the period allotment.';
            }
            if ($periodObligated !== null && $periodAllotted !== null && $periodObligated > $periodAllotted) {
                $errors['sections.financials.periodObligatedAmount'][] = 'Period obligated amount cannot exceed the period allotment.';
            }
            if ($periodUsed !== null && (($periodAllotted !== null && $periodUsed > $periodAllotted) || ($periodReleased !== null && $periodUsed > $periodReleased))) {
                $errors['sections.financials.periodUsedBudget'][] = 'Period utilized amount cannot exceed period allotted or released amounts.';
            }
        }

        foreach ($research->performanceItems as $index => $item) {
            $prefix = "sections.performance.performanceProjects.{$index}";
            $hasCumulative = $item->cumulative_target_value !== null || $item->cumulative_actual_value !== null;
            if ($hasCumulative && $item->cumulative_target_value === null) {
                $errors[$prefix.'.cumulativeTargetValue'][] = 'Cumulative target is required.';
            }
            if ($hasCumulative && $item->cumulative_actual_value === null) {
                $errors[$prefix.'.cumulativeActualValue'][] = 'Cumulative accomplishment is required.';
            }
            if ($hasCumulative && (float) ($item->physical_variance ?? 0) !== 0.0 && trim((string) $item->variance_explanation) === '') {
                $errors[$prefix.'.varianceExplanation'][] = 'Explain the target-versus-actual variance.';
            }
        }

        foreach ($research->parCorrectiveActions as $index => $action) {
            if (trim((string) $action->description) === '') {
                $errors["sections.highlights.correctiveActions.{$index}.description"][] = 'Corrective action is required.';
            }
            if (trim((string) $action->owner) === '') {
                $errors["sections.highlights.correctiveActions.{$index}.owner"][] = 'Corrective-action owner is required.';
            }
        }

        return $errors;
    }

    private function number(mixed $value): ?float
    {
        return $value === null || $value === '' || ! is_numeric($value) ? null : (float) $value;
    }
}
