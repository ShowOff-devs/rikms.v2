<?php

namespace App\Services\Reports;

use App\Models\Research;
use App\Support\DocumentTypes;
use Illuminate\Validation\ValidationException;

class ReportDraftServiceDispatcher
{
    public function __construct(
        private readonly DocumentTypeResolver $documentTypeResolver,
        private readonly PARDraftService $parDraftService,
        private readonly TerminalReportDraftService $terminalReportDraftService,
    ) {}

    /** @param array<string, mixed> $validated */
    public function persist(Research $research, array $validated, ?int $actorId = null): void
    {
        match ($this->documentTypeResolver->resolve($research)) {
            DocumentTypes::PROJECT_ACCOMPLISHMENT => $this->parDraftService->persist($research, $validated, $actorId),
            DocumentTypes::TERMINAL_REPORT => $this->terminalReportDraftService->persist($research, $validated, $actorId),
            DocumentTypes::RESEARCH_STUDY => null,
            default => throw ValidationException::withMessages([
                'document_type' => ['This record has ambiguous or invalid document classification and cannot be saved.'],
            ]),
        };
    }
}
