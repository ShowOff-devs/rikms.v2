<?php

namespace App\Services\Reports;

use App\Models\Research;
use App\Support\DocumentTypes;
use Illuminate\Validation\ValidationException;

class ReportSubmissionServiceDispatcher
{
    public function __construct(
        private readonly DocumentTypeResolver $documentTypeResolver,
        private readonly PARSubmissionService $parSubmissionService,
        private readonly TerminalReportSubmissionService $terminalReportSubmissionService,
    ) {}

    public function validate(Research $research): void
    {
        match ($this->documentTypeResolver->resolve($research)) {
            DocumentTypes::PROJECT_ACCOMPLISHMENT => $this->parSubmissionService->validate($research),
            DocumentTypes::TERMINAL_REPORT => $this->terminalReportSubmissionService->validate($research),
            DocumentTypes::RESEARCH_STUDY => null,
            default => throw ValidationException::withMessages([
                'document_type' => ['This record has ambiguous or invalid document classification and cannot be submitted.'],
            ]),
        };
    }
}
