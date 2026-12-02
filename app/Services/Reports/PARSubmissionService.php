<?php

namespace App\Services\Reports;

use App\Models\Research;
use App\Services\Projects\ProjectReportSeriesService;

class PARSubmissionService
{
    public function __construct(
        private readonly PARSubmissionValidator $validator,
        private readonly ProjectReportSeriesService $projectReportSeries,
    ) {}

    public function validate(Research $research): void
    {
        $this->projectReportSeries->assertResearchConsistency($research);
        $this->validator->validate($research);
    }
}
