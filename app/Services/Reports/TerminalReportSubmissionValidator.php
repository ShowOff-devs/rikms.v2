<?php

namespace App\Services\Reports;

use App\Models\Research;
use App\Support\DocumentTypes;

class TerminalReportSubmissionValidator extends AbstractReportSubmissionValidator
{
    public function validate(Research $research): void
    {
        $this->assertDocumentType($research, DocumentTypes::TERMINAL_REPORT);
        $this->validateCommon(
            $research,
            DocumentTypes::TERMINAL_REPORT,
            $this->reportingPeriodErrors($research),
        );
    }

    /** @return array<string, list<string>> */
    private function reportingPeriodErrors(Research $research): array
    {
        $research->loadMissing('reportDetail');

        return $research->reportDetail?->reporting_period === 'Final'
            ? []
            : ['sections.details.reportingPeriod' => ['Terminal Reports must use the Final reporting period.']];
    }
}
