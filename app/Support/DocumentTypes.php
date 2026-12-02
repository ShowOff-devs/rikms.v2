<?php

namespace App\Support;

final class DocumentTypes
{
    public const RESEARCH_STUDY = 'research-study';

    public const PROJECT_ACCOMPLISHMENT = 'project-accomplishment';

    public const TERMINAL_REPORT = 'terminal-report';

    public const ALL = [
        self::RESEARCH_STUDY,
        self::PROJECT_ACCOMPLISHMENT,
        self::TERMINAL_REPORT,
    ];

    public const REPORTS = [
        self::PROJECT_ACCOMPLISHMENT,
        self::TERMINAL_REPORT,
    ];
}
