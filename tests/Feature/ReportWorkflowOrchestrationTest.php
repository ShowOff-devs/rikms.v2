<?php

use App\Models\Agency;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\User;
use App\Services\Reports\DocumentTypeResolver;
use App\Services\Reports\PARDraftService;
use App\Services\Reports\PARSubmissionService;
use App\Services\Reports\ReportDraftServiceDispatcher;
use App\Services\Reports\ReportSubmissionServiceDispatcher;
use App\Services\Reports\TerminalReportDraftService;
use App\Services\Reports\TerminalReportSubmissionService;
use App\Support\DocumentTypes;
use Illuminate\Validation\ValidationException;

function workflowOrchestrationContext(string $suffix): array
{
    $agency = Agency::create([
        'slug' => "workflow-orchestration-{$suffix}-".str()->random(6),
        'name' => "Workflow Orchestration {$suffix}",
        'short_name' => str($suffix)->upper()->limit(12, '')->toString(),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
    $user = User::factory()->create([
        'agency_id' => $agency->id,
        'role' => 'agency_admin',
        'status' => 'active',
    ]);

    return [$agency, $user];
}

function workflowOrchestrationResearch(
    Agency $agency,
    User $user,
    ?string $documentType,
    string $category,
): Research {
    return Research::create([
        'slug' => 'workflow-orchestration-'.str()->random(8),
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'title' => 'Workflow orchestration fixture',
        'publication_year' => 2026,
        'category' => $category,
        'document_type' => $documentType,
        'status' => 'draft',
        'access_level' => 'restricted',
    ]);
}

test('draft dispatcher routes PAR Terminal Report and Research Study independently', function () {
    [$agency, $user] = workflowOrchestrationContext('draft-dispatch');
    $par = workflowOrchestrationResearch($agency, $user, DocumentTypes::PROJECT_ACCOMPLISHMENT, 'Terminal Report');
    $terminal = workflowOrchestrationResearch($agency, $user, DocumentTypes::TERMINAL_REPORT, 'Project Accomplishment Report');
    $researchStudy = workflowOrchestrationResearch($agency, $user, DocumentTypes::RESEARCH_STUDY, 'Research Study');

    $parService = new class extends PARDraftService
    {
        public int $calls = 0;

        public function __construct() {}

        public function persist(Research $research, array $validated, ?int $actorId = null): void
        {
            $this->calls++;
        }
    };
    $terminalService = new class extends TerminalReportDraftService
    {
        public int $calls = 0;

        public function __construct() {}

        public function persist(Research $research, array $validated, ?int $actorId = null): void
        {
            $this->calls++;
        }
    };
    $dispatcher = new ReportDraftServiceDispatcher(
        app(DocumentTypeResolver::class),
        $parService,
        $terminalService,
    );

    $dispatcher->persist($par, [], $user->id);
    $dispatcher->persist($terminal, [], $user->id);
    $dispatcher->persist($researchStudy, ['report_details' => ['reporting_period' => 'Q1']], $user->id);

    expect($parService->calls)->toBe(1)
        ->and($terminalService->calls)->toBe(1)
        ->and($researchStudy->fresh()->reportDetail)->toBeNull();
});

test('submission dispatcher routes each report to its independent service and isolates research studies', function () {
    [$agency, $user] = workflowOrchestrationContext('submission-dispatch');
    $par = workflowOrchestrationResearch($agency, $user, DocumentTypes::PROJECT_ACCOMPLISHMENT, 'Terminal Report');
    $terminal = workflowOrchestrationResearch($agency, $user, DocumentTypes::TERMINAL_REPORT, 'Project Accomplishment Report');
    $researchStudy = workflowOrchestrationResearch($agency, $user, DocumentTypes::RESEARCH_STUDY, 'Research Study');

    $parService = new class extends PARSubmissionService
    {
        public int $calls = 0;

        public function __construct() {}

        public function validate(Research $research): void
        {
            $this->calls++;
        }
    };
    $terminalService = new class extends TerminalReportSubmissionService
    {
        public int $calls = 0;

        public function __construct() {}

        public function validate(Research $research): void
        {
            $this->calls++;
        }
    };
    $dispatcher = new ReportSubmissionServiceDispatcher(
        app(DocumentTypeResolver::class),
        $parService,
        $terminalService,
    );

    $dispatcher->validate($par);
    $dispatcher->validate($terminal);
    $dispatcher->validate($researchStudy);

    expect($parService->calls)->toBe(1)
        ->and($terminalService->calls)->toBe(1);
});

test('legacy dispatch remains narrow and ambiguous draft classification fails safely', function () {
    [$agency, $user] = workflowOrchestrationContext('legacy-dispatch');
    $legacyTerminal = workflowOrchestrationResearch($agency, $user, null, 'Terminal Report');

    app(ReportDraftServiceDispatcher::class)->persist($legacyTerminal, [
        'report_details' => ['reporting_period' => 'Final'],
    ], $user->id);

    expect($legacyTerminal->fresh()->reportDetail->reporting_period)->toBe('Final');

    $ambiguous = workflowOrchestrationResearch($agency, $user, null, 'Terminal Report');
    ResearchFile::create([
        'research_id' => $ambiguous->id,
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'original_name' => 'ambiguous.pdf',
        'stored_name' => 'ambiguous.pdf',
        'disk' => 'local',
        'path' => "workflow-orchestration/{$ambiguous->id}/ambiguous.pdf",
        'mime_type' => 'application/pdf',
        'extension' => 'pdf',
        'size_bytes' => 100,
        'checksum' => hash('sha256', "ambiguous:{$ambiguous->id}"),
        'file_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        'status' => 'active',
        'uploaded_at' => now(),
    ]);

    expect(fn () => app(ReportDraftServiceDispatcher::class)->persist($ambiguous, [
        'report_details' => ['reporting_period' => 'Final'],
    ], $user->id))->toThrow(ValidationException::class)
        ->and($ambiguous->fresh()->reportDetail)->toBeNull();
});

test('document-specific submission services reject the opposite report type', function () {
    [$agency, $user] = workflowOrchestrationContext('wrong-service');
    $par = workflowOrchestrationResearch($agency, $user, DocumentTypes::PROJECT_ACCOMPLISHMENT, 'Project Accomplishment Report');
    $terminal = workflowOrchestrationResearch($agency, $user, DocumentTypes::TERMINAL_REPORT, 'Terminal Report');

    expect(fn () => app(PARSubmissionService::class)->validate($terminal))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(TerminalReportSubmissionService::class)->validate($par))
        ->toThrow(ValidationException::class);
});
