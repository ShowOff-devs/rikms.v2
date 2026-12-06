<?php

namespace App\Services\Reports;

use App\Models\Research;

class ReportSubmissionValidator
{
    public function __construct(private readonly ReportSubmissionServiceDispatcher $dispatcher) {}

    public function validate(Research $research): void
    {
        $this->dispatcher->validate($research);
    }
}
