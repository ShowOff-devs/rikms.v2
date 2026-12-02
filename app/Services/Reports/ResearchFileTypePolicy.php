<?php

namespace App\Services\Reports;

use App\Models\Research;
use App\Support\DocumentTypes;

class ResearchFileTypePolicy
{
    public const RESEARCH_DOCUMENT = 'research_document';

    public const TERMINAL_REPORT = DocumentTypes::TERMINAL_REPORT;

    public const PROJECT_ACCOMPLISHMENT = DocumentTypes::PROJECT_ACCOMPLISHMENT;

    public function __construct(private readonly DocumentTypeResolver $documentTypeResolver) {}

    public const MAIN_FILE_TYPES = [
        self::RESEARCH_DOCUMENT,
        self::TERMINAL_REPORT,
        self::PROJECT_ACCOMPLISHMENT,
    ];

    public const REPORT_MAIN_FILE_TYPES = [
        self::TERMINAL_REPORT,
        self::PROJECT_ACCOMPLISHMENT,
    ];

    public function mainFileType(Research $research): ?string
    {
        return match ($this->documentTypeResolver->resolve($research)) {
            DocumentTypes::TERMINAL_REPORT => self::TERMINAL_REPORT,
            DocumentTypes::PROJECT_ACCOMPLISHMENT => self::PROJECT_ACCOMPLISHMENT,
            DocumentTypes::RESEARCH_STUDY => self::RESEARCH_DOCUMENT,
            default => null,
        };
    }

    public function isMainFileType(?string $fileType): bool
    {
        return in_array($fileType, self::MAIN_FILE_TYPES, true);
    }
}
