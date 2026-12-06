<?php

namespace App\Services\Analytics;

use App\Models\Research;
use App\Services\Reports\DocumentTypeResolver;
use App\Support\DocumentTypes;

class ReportTypeResolver
{
    public const TERMINAL_REPORT = DocumentTypes::TERMINAL_REPORT;

    public const PROJECT_ACCOMPLISHMENT = DocumentTypes::PROJECT_ACCOMPLISHMENT;

    public const NOT_APPLICABLE = 'not_applicable';

    public function __construct(private readonly DocumentTypeResolver $documentTypeResolver) {}

    public function resolve(Research $research): string
    {
        $documentType = $this->documentTypeResolver->resolve($research);

        return in_array($documentType, DocumentTypes::REPORTS, true)
            ? $documentType
            : self::NOT_APPLICABLE;
    }

    public function isReport(Research $research): bool
    {
        return $this->resolve($research) !== self::NOT_APPLICABLE;
    }
}
