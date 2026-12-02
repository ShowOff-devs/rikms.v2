<?php

namespace App\Services\Reports;

use App\Models\Research;
use App\Services\Projects\ProjectReportSeriesService;

class TerminalReportSubmissionService
{
    public function __construct(
        private readonly TerminalReportSubmissionValidator $validator,
        private readonly ProjectReportSeriesService $projectReportSeries,
    ) {}

    public function validate(Research $research): void
    {
        $this->projectReportSeries->assertResearchConsistency($research);
        $this->validator->validate($research);
    }
}
