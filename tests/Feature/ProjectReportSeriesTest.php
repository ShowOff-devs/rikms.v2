<?php

use App\Models\Agency;
use App\Models\Project;
use App\Models\Research;
use App\Models\ResearchReportDetail;
use App\Models\Role;
use App\Models\User;
use App\Services\Projects\ProjectReportSeriesService;
use App\Support\DocumentTypes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;

function projectSeriesAgency(string $suffix): Agency
{
    return Agency::create([
        'slug' => "project-series-{$suffix}-".str()->random(6),
        'name' => "Project Series {$suffix}",
        'short_name' => str($suffix)->upper()->limit(12, '')->toString(),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

function projectSeriesUser(Agency $agency): User
{
    $user = User::factory()->create([
        'agency_id' => $agency->id,
        'role' => 'agency_admin',
        'status' => 'active',
    ]);
    $role = Role::updateOrCreate(
        ['slug' => 'agency_admin'],
        [
            'name' => 'Agency Admin',
            'display_name' => 'Agency Admin',
            'is_system' => true,
            'is_active' => true,
        ],
    );
    $user->roles()->syncWithoutDetaching([$role->id => ['assigned_at' => now()]]);

    return $user;
}

function projectSeriesResearch(
    Agency $agency,
    User $user,
    string $documentType,
    string $period,
    string $status = 'draft',
): Research {
    $research = Research::create([
        'slug' => 'project-series-report-'.str()->random(8),
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'title' => "{$documentType} {$period}",
        'abstract' => 'Project report-series test fixture.',
        'authors' => ['Series Tester'],
        'publication_year' => 2026,
        'category' => $documentType === DocumentTypes::TERMINAL_REPORT
            ? 'Terminal Report'
            : 'Project Accomplishment Report',
        'document_type' => $documentType,
        'status' => $status,
        'access_level' => 'restricted',
    ]);
    ResearchReportDetail::create([
        'research_id' => $research->id,
        'reporting_period' => $period,
    ]);

    return $research;
}

test('projects belong to an agency normalize scoped codes and allow multiple null codes', function () {
    $agency = projectSeriesAgency('project-model');
    $otherAgency = projectSeriesAgency('project-model-other');
    $service = app(ProjectReportSeriesService::class);

    $project = $service->createProject($agency, [
        'project_code' => '  rikms-001  ',
        'title' => 'Regional Knowledge Project',
        'start_date' => '2026-01-01',
        'end_date' => '2027-12-31',
    ]);
    $sameCodeOtherAgency = $service->createProject($otherAgency, [
        'project_code' => 'RIKMS-001',
        'title' => 'Other Agency Project',
    ]);
    $nullableOne = $service->createProject($agency, ['title' => 'Uncoded Project One']);
    $nullableTwo = $service->createProject($agency, ['project_code' => '  ', 'title' => 'Uncoded Project Two']);

    expect($project->project_code)->toBe('RIKMS-001')
        ->and($project->agency->is($agency))->toBeTrue()
        ->and($agency->fresh()->projects->modelKeys())->toContain($project->id, $nullableOne->id, $nullableTwo->id)
        ->and($sameCodeOtherAgency->project_code)->toBe('RIKMS-001')
        ->and($nullableOne->project_code)->toBeNull()
        ->and($nullableTwo->project_code)->toBeNull();

    expect(fn () => $service->createProject($agency, [
        'project_code' => 'rikms-001',
        'title' => 'Duplicate Agency Code',
    ]))->toThrow(QueryException::class);
});

test('one project supports multiple PAR series and an independent Terminal Report series', function () {
    $agency = projectSeriesAgency('series-types');
    $service = app(ProjectReportSeriesService::class);
    $project = $service->createProject($agency, ['title' => 'Multi-period Project']);

    $q1 = $service->createSeries($project, $agency->id, [
        'document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        'reporting_year' => 2026,
        'reporting_period' => 'Q1',
    ]);
    $q2 = $service->createSeries($project, $agency->id, [
        'document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        'reporting_year' => 2026,
        'reporting_period' => 'Q2',
    ]);
    $terminal = $service->createSeries($project, $agency->id, [
        'document_type' => DocumentTypes::TERMINAL_REPORT,
        'reporting_year' => 2026,
        'reporting_period' => 'Final',
    ]);

    expect($project->fresh()->reportSeries)->toHaveCount(3)
        ->and($q1->project->is($project))->toBeTrue()
        ->and($q2->id)->not->toBe($q1->id)
        ->and($terminal->document_type)->toBe(DocumentTypes::TERMINAL_REPORT);
});

test('series validation rejects invalid type period year and project date boundaries', function (array $seriesData) {
    $agency = projectSeriesAgency('invalid-series-'.str()->random(4));
    $service = app(ProjectReportSeriesService::class);
    $project = $service->createProject($agency, [
        'title' => 'Bounded Project',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
    ]);

    expect(fn () => $service->createSeries($project, $agency->id, $seriesData))
        ->toThrow(ValidationException::class);
})->with([
    'research study is not a report series' => [[
        'document_type' => DocumentTypes::RESEARCH_STUDY,
        'reporting_year' => 2026,
        'reporting_period' => 'Q1',
    ]],
    'PAR requires a reporting year' => [[
        'document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        'reporting_period' => 'Q1',
    ]],
    'PAR cannot use Final' => [[
        'document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        'reporting_year' => 2026,
        'reporting_period' => 'Final',
    ]],
    'Terminal Report cannot use a quarter' => [[
        'document_type' => DocumentTypes::TERMINAL_REPORT,
        'reporting_year' => 2026,
        'reporting_period' => 'Q4',
    ]],
    'year is bounded' => [[
        'document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        'reporting_year' => 1800,
        'reporting_period' => 'Annual',
    ]],
    'period dates must be ordered' => [[
        'document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        'reporting_year' => 2026,
        'reporting_period' => 'Q1',
        'period_start_date' => '2026-04-01',
        'period_end_date' => '2026-03-31',
    ]],
    'period cannot predate project' => [[
        'document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        'reporting_year' => 2026,
        'reporting_period' => 'Q1',
        'period_start_date' => '2025-12-31',
    ]],
    'period cannot exceed project' => [[
        'document_type' => DocumentTypes::TERMINAL_REPORT,
        'reporting_year' => 2026,
        'reporting_period' => 'Final',
        'period_end_date' => '2027-01-01',
    ]],
]);

test('research association enforces agency type year period and identity immutability', function () {
    $agency = projectSeriesAgency('association');
    $otherAgency = projectSeriesAgency('association-other');
    $user = projectSeriesUser($agency);
    $otherUser = projectSeriesUser($otherAgency);
    $service = app(ProjectReportSeriesService::class);
    $project = $service->createProject($agency, ['title' => 'Association Project']);
    $parSeries = $service->createSeries($project, $agency->id, [
        'document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        'reporting_year' => 2026,
        'reporting_period' => 'Q1',
    ]);
    $otherParSeries = $service->createSeries($project, $agency->id, [
        'document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        'reporting_year' => 2026,
        'reporting_period' => 'Q1',
    ]);
    $par = projectSeriesResearch($agency, $user, DocumentTypes::PROJECT_ACCOMPLISHMENT, 'Q1');

    $associated = $service->associateResearch($par, $parSeries, $agency->id);

    expect($associated->projectReportSeries->is($parSeries))->toBeTrue()
        ->and($parSeries->fresh()->researchVersions->modelKeys())->toContain($par->id);

    expect(fn () => $service->associateResearch($associated, $otherParSeries, $agency->id))
        ->toThrow(ValidationException::class);

    $terminal = projectSeriesResearch($agency, $user, DocumentTypes::TERMINAL_REPORT, 'Final');
    expect(fn () => $service->associateResearch($terminal, $parSeries, $agency->id))
        ->toThrow(ValidationException::class);

    $crossAgency = projectSeriesResearch($otherAgency, $otherUser, DocumentTypes::PROJECT_ACCOMPLISHMENT, 'Q1');
    expect(fn () => $service->associateResearch($crossAgency, $parSeries, $otherAgency->id))
        ->toThrow(ValidationException::class);

    $wrongPeriod = projectSeriesResearch($agency, $user, DocumentTypes::PROJECT_ACCOMPLISHMENT, 'Q2');
    expect(fn () => $service->associateResearch($wrongPeriod, $parSeries, $agency->id))
        ->toThrow(ValidationException::class);
});

test('ordinary report endpoints prohibit client-controlled series assignment', function () {
    $agency = projectSeriesAgency('client-prohibited');
    $user = projectSeriesUser($agency);

    $this->actingAs($user)
        ->postJson('/api/agency/research/reports/project-accomplishment', [
            'title' => 'Forged project association',
            'project_report_series_id' => 1,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('project_report_series_id');

    $researchId = $this->actingAs($user)
        ->postJson('/api/agency/research/reports/project-accomplishment', [
            'title' => 'Protected project association',
        ])
        ->assertCreated()
        ->json('data.id');

    $this->actingAs($user)
        ->patchJson("/api/agency/research/{$researchId}", [
            'project_report_series_id' => 1,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('project_report_series_id');
});

test('new revisions retain the same logical report series', function () {
    $agency = projectSeriesAgency('revision');
    $user = projectSeriesUser($agency);
    $service = app(ProjectReportSeriesService::class);
    $project = $service->createProject($agency, ['title' => 'Revision Project']);
    $series = $service->createSeries($project, $agency->id, [
        'document_type' => DocumentTypes::TERMINAL_REPORT,
        'reporting_year' => 2026,
        'reporting_period' => 'Final',
    ]);
    $published = projectSeriesResearch($agency, $user, DocumentTypes::TERMINAL_REPORT, 'Final', 'published');
    $service->associateResearch($published, $series, $agency->id);

    $revisionId = $this->actingAs($user)
        ->postJson("/api/agency/research/{$published->id}/revision")
        ->assertCreated()
        ->json('data.id');

    $revision = Research::findOrFail($revisionId);

    expect($revision->revision_parent_id)->toBe($published->id)
        ->and($revision->project_report_series_id)->toBe($series->id)
        ->and($series->fresh()->researchVersions->modelKeys())->toContain($published->id, $revision->id);
});

test('draft and submission orchestration preserve an existing report series identity', function () {
    $agency = projectSeriesAgency('workflow-series');
    $user = projectSeriesUser($agency);
    $service = app(ProjectReportSeriesService::class);
    $project = $service->createProject($agency, ['title' => 'Workflow Series Project']);
    $series = $service->createSeries($project, $agency->id, [
        'document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        'reporting_year' => 2026,
        'reporting_period' => 'Q1',
    ]);
    $research = projectSeriesResearch($agency, $user, DocumentTypes::PROJECT_ACCOMPLISHMENT, 'Q1');
    $service->associateResearch($research, $series, $agency->id);

    $this->actingAs($user)
        ->patchJson("/api/agency/research/{$research->id}", [
            'expected_draft_version' => 0,
            'report_details' => ['reporting_period' => 'Q2'],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('project_report_series_id');

    expect($research->fresh()->reportDetail->reporting_period)->toBe('Q1')
        ->and($research->fresh()->reportDetail->draft_version)->toBe(0)
        ->and($research->fresh()->project_report_series_id)->toBe($series->id);

    $research->reportDetail()->update(['reporting_period' => 'Q2']);

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$research->id}/submit", [
            'expected_draft_version' => 0,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('project_report_series_id');

    expect($research->fresh()->status)->toBe('draft');
});

test('legacy research remains readable without a project or series association', function () {
    $agency = projectSeriesAgency('legacy-null');
    $user = projectSeriesUser($agency);
    $legacy = projectSeriesResearch($agency, $user, DocumentTypes::PROJECT_ACCOMPLISHMENT, 'Annual');
    $legacy->forceFill(['document_type' => null])->save();

    $this->actingAs($user)
        ->getJson("/api/agency/research/{$legacy->id}")
        ->assertOk();

    expect($legacy->fresh()->project_report_series_id)->toBeNull()
        ->and($legacy->fresh()->projectReportSeries)->toBeNull();
});

test('project series audit is read only and identifies duplicates and deterministic revision links', function () {
    $agency = projectSeriesAgency('audit');
    $user = projectSeriesUser($agency);
    $service = app(ProjectReportSeriesService::class);
    $project = $service->createProject($agency, ['project_code' => 'AUDIT-1', 'title' => 'Audit Project']);
    $series = $service->createSeries($project, $agency->id, [
        'document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        'reporting_year' => 2026,
        'reporting_period' => 'Q1',
    ]);
    $service->createSeries($project, $agency->id, [
        'document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        'reporting_year' => 2026,
        'reporting_period' => 'Q1',
    ]);
    $parent = projectSeriesResearch($agency, $user, DocumentTypes::PROJECT_ACCOMPLISHMENT, 'Q1');
    $service->associateResearch($parent, $series, $agency->id);
    $revision = projectSeriesResearch($agency, $user, DocumentTypes::PROJECT_ACCOMPLISHMENT, 'Q1');
    $revision->forceFill(['revision_parent_id' => $parent->id, 'revision_number' => 2])->save();

    $before = [
        'projects' => Project::query()->count(),
        'series' => $project->reportSeries()->count(),
        'research' => Research::query()->count(),
    ];

    expect(Artisan::call('rikms:project-series-audit', ['--json' => true]))->toBe(0);
    $summary = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($summary['potential_duplicate_series'])->toHaveCount(1)
        ->and($summary['potential_duplicate_series'][0]['series_count'])->toBe(2)
        ->and($summary['eligible_for_deterministic_association'])->toContain($revision->id);

    expect([
        'projects' => Project::query()->count(),
        'series' => $project->reportSeries()->count(),
        'research' => Research::query()->count(),
    ])->toBe($before)
        ->and($revision->fresh()->project_report_series_id)->toBeNull();
});
