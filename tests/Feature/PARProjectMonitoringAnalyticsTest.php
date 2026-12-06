<?php

use App\Models\Agency;
use App\Models\Research;
use App\Models\Role;
use App\Models\User;

function phase7bAgency(string $slug): Agency
{
    return Agency::create([
        'slug' => $slug.'-'.str()->random(5),
        'name' => str($slug)->headline()->toString(),
        'short_name' => str($slug)->upper()->limit(12, '')->toString(),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

function phase7bUser(string $role, ?Agency $agency = null): User
{
    $user = User::factory()->create([
        'agency_id' => $agency?->id,
        'role' => $role,
        'status' => 'active',
        'two_factor_secret' => $role === 'super_admin' ? encrypt('phase7b-secret') : null,
        'two_factor_recovery_codes' => $role === 'super_admin' ? encrypt(json_encode(['phase7b-code'])) : null,
        'two_factor_confirmed_at' => $role === 'super_admin' ? now() : null,
    ]);
    $roleRecord = Role::updateOrCreate(['slug' => $role], [
        'name' => str($role)->headline()->toString(),
        'display_name' => str($role)->headline()->toString(),
        'is_system' => true,
        'is_active' => true,
    ]);
    $user->roles()->syncWithoutDetaching([$roleRecord->id => ['assigned_at' => now()]]);

    return $user->refresh();
}

function phase7bPar(Agency $agency, User $user, array $attributes = [], array $detail = []): Research
{
    $seriesId = $attributes['project_report_series_id'] ?? null;
    unset($attributes['project_report_series_id']);

    $research = Research::create(array_replace([
        'slug' => 'phase7b-par-'.str()->random(8),
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'title' => 'Phase 7B PAR',
        'abstract' => 'PAR analytics fixture',
        'authors' => ['Analytics Tester'],
        'document_type' => 'project-accomplishment',
        'category' => 'Project Accomplishment Report',
        'publication_year' => 2026,
        'status' => 'submitted',
        'access_level' => 'restricted',
        'revision_number' => 1,
    ], $attributes));
    if ($seriesId !== null) {
        $research->forceFill(['project_report_series_id' => $seriesId])->save();
    }
    $research->reportDetail()->create(array_replace([
        'reporting_period' => 'Q1',
        'period_start_date' => '2026-01-01',
        'period_end_date' => '2026-03-31',
        'period_allotted_budget' => '100.00',
        'period_released_amount' => '80.00',
        'period_obligated_amount' => '70.00',
        'period_utilized_amount' => '40.00',
        'allotted_budget' => '500.00',
        'released_amount' => '400.00',
        'obligated_amount' => '300.00',
        'utilized_amount' => '200.00',
    ], $detail));

    return $research->refresh();
}

test('PAR monitoring analytics are logical revision aware agency scoped and preserve units', function () {
    $agency = phase7bAgency('phase7b-owner');
    $otherAgency = phase7bAgency('phase7b-other');
    $user = phase7bUser('agency_admin', $agency);
    $otherUser = phase7bUser('agency_admin', $otherAgency);
    $project = $agency->projects()->create(['project_code' => 'P7B', 'title' => 'Project Seven']);
    $q1 = $project->reportSeries()->create([
        'document_type' => 'project-accomplishment',
        'reporting_year' => 2026,
        'reporting_period' => 'Q1',
    ]);
    $q2 = $project->reportSeries()->create([
        'document_type' => 'project-accomplishment',
        'reporting_year' => 2026,
        'reporting_period' => 'Q2',
    ]);

    phase7bPar($agency, $user, ['project_report_series_id' => $q1->id, 'revision_number' => 1], [
        'period_utilized_amount' => '20.00',
    ]);
    $latestQ1 = phase7bPar($agency, $user, ['project_report_series_id' => $q1->id, 'revision_number' => 2], [
        'period_utilized_amount' => '40.00',
    ]);
    $latestQ1->performanceItems()->create([
        'project_name' => 'People trained', 'target_numeric_value' => 10, 'actual_numeric_value' => 12,
        'physical_variance' => 2, 'unit' => 'people', 'sort_order' => 0,
    ]);
    $latestQ1->performanceItems()->create([
        'project_name' => 'Sites completed', 'target_numeric_value' => 5, 'actual_numeric_value' => 4,
        'physical_variance' => -1, 'unit' => 'sites', 'sort_order' => 1,
    ]);
    $latestQ1->parIssues()->create(['description' => 'Open issue', 'status' => 'open']);
    $latestQ1->parCorrectiveActions()->create([
        'description' => 'Late action', 'owner' => 'Project Lead', 'due_date' => today()->subDay(), 'status' => 'in-progress',
    ]);
    $latestQ1->parCorrectiveActions()->create([
        'description' => 'Due today', 'owner' => 'Project Lead', 'due_date' => today(), 'status' => 'planned',
    ]);
    $latestQ1->parNextPeriodActivities()->create([
        'activity' => 'Train more people', 'target_value' => 8, 'target_unit' => 'people',
    ]);

    phase7bPar($agency, $user, ['project_report_series_id' => $q2->id], [
        'reporting_period' => 'Q2',
        'period_start_date' => '2026-04-01',
        'period_end_date' => '2026-06-30',
        'period_allotted_budget' => '0.00',
        'period_released_amount' => '0.00',
        'period_obligated_amount' => null,
        'period_utilized_amount' => '0.00',
        'allotted_budget' => '700.00',
        'released_amount' => '600.00',
        'obligated_amount' => '500.00',
        'utilized_amount' => '300.00',
    ]);
    phase7bPar($agency, $user, ['title' => 'Legacy unassociated PAR']);
    phase7bPar($otherAgency, $otherUser, ['title' => 'Other agency PAR']);

    $data = $this->actingAs($user)
        ->getJson('/api/agency/analytics/project-reports/overview?report_type=project-accomplishment&count_mode=logical')
        ->assertOk()
        ->json('data');

    expect($data['summary']['total_reports'])->toBe(4)
        ->and($data['summary']['counted_reports'])->toBe(3)
        ->and($data['monitoring']['counting']['research_version_count'])->toBe(4)
        ->and($data['monitoring']['counting']['logical_report_count'])->toBe(3)
        ->and($data['monitoring']['counting']['logical_project_count'])->toBe(1)
        ->and($data['monitoring']['counting']['legacy_unassociated_report_count'])->toBe(1)
        ->and($data['monitoring']['par']['period_financial']['utilized_amount'])->toBe('80.00')
        ->and($data['monitoring']['par']['period_financial']['reports_with_data'])->toBe(3)
        ->and($data['monitoring']['par']['cumulative_financial_latest_by_project']['utilized_amount'])->toBe('300.00')
        ->and($data['monitoring']['par']['cumulative_financial_latest_by_project']['excluded_unassociated_reports'])->toBe(1)
        ->and($data['monitoring']['par']['physical_by_unit'])->toHaveCount(2)
        ->and($data['monitoring']['par']['issues']['unresolved'])->toBe(1)
        ->and($data['monitoring']['par']['corrective_actions']['overdue'])->toBe(1)
        ->and($data['monitoring']['par']['corrective_actions']['due_today'])->toBe(1);

    $this->actingAs($user)
        ->getJson('/api/agency/analytics/project-reports/'.$latestQ1->id)
        ->assertOk()
        ->assertJsonPath('data.project_context.project_id', $project->id)
        ->assertJsonPath('data.project_context.revision_number', 2)
        ->assertJsonPath('data.performance_items.0.unit', 'people')
        ->assertJsonPath('data.performance_items.0.physical_variance', '2.0000')
        ->assertJsonPath('data.par_monitoring.period_financial.utilized_amount', '40.00')
        ->assertJsonPath('data.par_monitoring.corrective_actions.0.is_overdue', true);
});

test('admin project and agency filters do not leak PAR monitoring', function () {
    $first = phase7bAgency('phase7b-admin-first');
    $second = phase7bAgency('phase7b-admin-second');
    $firstUser = phase7bUser('agency_admin', $first);
    $secondUser = phase7bUser('agency_admin', $second);
    $admin = phase7bUser('super_admin');
    $firstProject = $first->projects()->create(['project_code' => 'FIRST', 'title' => 'First Project']);
    $secondProject = $second->projects()->create(['project_code' => 'SECOND', 'title' => 'Second Project']);
    $firstSeries = $firstProject->reportSeries()->create([
        'document_type' => 'project-accomplishment', 'reporting_year' => 2026, 'reporting_period' => 'Q1',
    ]);
    $secondSeries = $secondProject->reportSeries()->create([
        'document_type' => 'project-accomplishment', 'reporting_year' => 2026, 'reporting_period' => 'Q1',
    ]);
    phase7bPar($first, $firstUser, ['project_report_series_id' => $firstSeries->id]);
    phase7bPar($second, $secondUser, ['project_report_series_id' => $secondSeries->id]);

    $this->actingAs($firstUser)
        ->getJson('/api/agency/analytics/project-reports/overview?project_id='.$secondProject->id)
        ->assertOk()
        ->assertJsonPath('data.monitoring.counting.logical_report_count', 0);

    $this->actingAs($admin)
        ->getJson('/api/admin/analytics/project-reports/overview?agency_id='.$second->id.'&project_id='.$secondProject->id)
        ->assertOk()
        ->assertJsonPath('data.monitoring.counting.logical_project_count', 1)
        ->assertJsonPath('data.monitoring.par.logical_report_count', 1);
});

test('archived reports appear only when explicitly filtered and Terminal Reports stay outside PAR metrics', function () {
    $agency = phase7bAgency('phase7b-status');
    $user = phase7bUser('agency_admin', $agency);
    phase7bPar($agency, $user, ['status' => 'archived', 'archived_at' => now()]);
    Research::create([
        'slug' => 'phase7b-terminal-'.str()->random(6), 'agency_id' => $agency->id, 'uploaded_by' => $user->id,
        'title' => 'Terminal report', 'document_type' => 'terminal-report', 'category' => 'Terminal Report',
        'publication_year' => 2026, 'status' => 'submitted', 'access_level' => 'restricted',
    ]);
    Research::create([
        'slug' => 'phase7b-study-'.str()->random(6), 'agency_id' => $agency->id, 'uploaded_by' => $user->id,
        'title' => 'Research study', 'document_type' => 'research-study', 'category' => 'Research Study',
        'publication_year' => 2026, 'status' => 'submitted', 'access_level' => 'restricted',
    ]);

    $this->actingAs($user)
        ->getJson('/api/agency/analytics/project-reports/overview')
        ->assertOk()
        ->assertJsonPath('data.summary.total_reports', 1)
        ->assertJsonPath('data.monitoring.par.logical_report_count', 0);

    $this->actingAs($user)
        ->getJson('/api/agency/analytics/project-reports/overview?workflow_status=archived')
        ->assertOk()
        ->assertJsonPath('data.summary.total_reports', 1)
        ->assertJsonPath('data.monitoring.par.logical_report_count', 1);
});

test('cumulative project finances use reporting period and financial as-of precedence without workflow ranking', function () {
    $agency = phase7bAgency('phase7b-precedence');
    $user = phase7bUser('agency_admin', $agency);
    $project = $agency->projects()->create(['project_code' => 'ORDER', 'title' => 'Ordering Project']);
    $q1 = $project->reportSeries()->create([
        'document_type' => 'project-accomplishment',
        'reporting_year' => 2026,
        'reporting_period' => 'Q1',
        'period_start_date' => '2026-01-01',
        'period_end_date' => '2026-03-31',
    ]);
    $q2LaterAsOf = $project->reportSeries()->create([
        'document_type' => 'project-accomplishment',
        'reporting_year' => 2026,
        'reporting_period' => 'Q2',
        'period_start_date' => '2026-04-01',
        'period_end_date' => '2026-06-30',
    ]);
    $q2EarlierAsOf = $project->reportSeries()->create([
        'document_type' => 'project-accomplishment',
        'reporting_year' => 2026,
        'reporting_period' => 'Q2',
        'period_start_date' => '2026-04-01',
        'period_end_date' => '2026-06-30',
    ]);

    phase7bPar($agency, $user, ['project_report_series_id' => $q1->id, 'status' => 'approved'], [
        'financial_as_of_date' => '2026-12-31',
        'utilized_amount' => '900.00',
    ]);
    phase7bPar($agency, $user, ['project_report_series_id' => $q2LaterAsOf->id, 'status' => 'submitted'], [
        'reporting_period' => 'Q2',
        'period_start_date' => '2026-04-01',
        'period_end_date' => '2026-06-30',
        'financial_as_of_date' => '2026-06-30',
        'utilized_amount' => '300.00',
    ]);
    phase7bPar($agency, $user, ['project_report_series_id' => $q2EarlierAsOf->id, 'status' => 'approved'], [
        'reporting_period' => 'Q2',
        'period_start_date' => '2026-04-01',
        'period_end_date' => '2026-06-30',
        'financial_as_of_date' => '2026-05-31',
        'utilized_amount' => '200.00',
    ]);

    $monitoring = $this->actingAs($user)
        ->getJson('/api/agency/analytics/project-reports/overview?report_type=project-accomplishment')
        ->assertOk()
        ->json('data.monitoring.par');

    expect($monitoring['cumulative_financial_latest_by_project']['utilized_amount'])->toBe('300.00')
        ->and($monitoring['cumulative_selection']['same_project_period_candidate_groups'])->toBe(1)
        ->and($monitoring['cumulative_selection']['financial_as_of_outside_period'])->toBe(1)
        ->and($monitoring['cumulative_selection']['workflow_precedence'])->toBe('none; use workflow_status filter')
        ->and($monitoring['cumulative_selection']['selected_workflow_statuses'])->toContain([
            'status' => 'submitted',
            'count' => 1,
        ]);

    $this->actingAs($user)
        ->getJson('/api/agency/analytics/project-reports/overview?report_type=project-accomplishment&workflow_status=approved')
        ->assertOk()
        ->assertJsonPath('data.monitoring.par.cumulative_financial_latest_by_project.utilized_amount', '200.00');
});

test('project history reports truncation without reducing complete aggregate totals', function () {
    $agency = phase7bAgency('phase7b-history');
    $user = phase7bUser('agency_admin', $agency);

    foreach (range(1, 101) as $sequence) {
        $project = $agency->projects()->create([
            'project_code' => 'H'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT),
            'title' => 'History Project '.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT),
        ]);
        $series = $project->reportSeries()->create([
            'document_type' => 'project-accomplishment',
            'reporting_year' => 2026,
            'reporting_period' => 'Q1',
        ]);
        phase7bPar($agency, $user, [
            'project_report_series_id' => $series->id,
            'title' => 'History PAR '.$sequence,
        ]);
    }

    $data = $this->actingAs($user)
        ->getJson('/api/agency/analytics/project-reports/overview?report_type=project-accomplishment&count_mode=logical')
        ->assertOk()
        ->json('data');

    expect($data['summary']['counted_reports'])->toBe(101)
        ->and($data['monitoring']['counting']['logical_project_count'])->toBe(101)
        ->and($data['monitoring']['par']['project_reporting_history'])->toHaveCount(100)
        ->and($data['monitoring']['par']['project_reporting_history_meta'])->toBe([
            'total' => 101,
            'returned' => 100,
            'limit' => 100,
            'truncated' => true,
        ]);
});

test('revision precedence and stable id tie breaking are deterministic while inactive records stay excluded', function () {
    $agency = phase7bAgency('phase7b-revision-order');
    $user = phase7bUser('agency_admin', $agency);
    $project = $agency->projects()->create(['project_code' => 'REV', 'title' => 'Revision Project']);
    $q1 = $project->reportSeries()->create([
        'document_type' => 'project-accomplishment',
        'reporting_year' => 2026,
        'reporting_period' => 'Q1',
    ]);
    $q2 = $project->reportSeries()->create([
        'document_type' => 'project-accomplishment',
        'reporting_year' => 2026,
        'reporting_period' => 'Q2',
    ]);

    phase7bPar($agency, $user, [
        'project_report_series_id' => $q1->id,
        'revision_number' => 2,
    ], [
        'financial_as_of_date' => '2026-03-31',
        'period_utilized_amount' => '222.00',
        'utilized_amount' => '222.00',
    ]);
    phase7bPar($agency, $user, [
        'project_report_series_id' => $q1->id,
        'revision_number' => 1,
    ], [
        'financial_as_of_date' => '2026-03-31',
        'period_utilized_amount' => '111.00',
        'utilized_amount' => '111.00',
    ]);
    phase7bPar($agency, $user, [
        'project_report_series_id' => $q2->id,
        'revision_number' => 1,
    ], [
        'reporting_period' => 'Q2',
        'financial_as_of_date' => '2026-06-29',
        'period_utilized_amount' => '333.00',
        'utilized_amount' => '333.00',
    ]);
    phase7bPar($agency, $user, [
        'project_report_series_id' => $q2->id,
        'revision_number' => 1,
    ], [
        'reporting_period' => 'Q2',
        'financial_as_of_date' => '2026-06-30',
        'period_utilized_amount' => '444.00',
        'utilized_amount' => '444.00',
    ]);
    phase7bPar($agency, $user, [
        'status' => 'superseded',
        'title' => 'Excluded superseded PAR',
    ], [
        'period_utilized_amount' => '999.00',
        'utilized_amount' => '999.00',
    ]);
    phase7bPar($agency, $user, [
        'status' => 'archived',
        'archived_at' => now(),
        'title' => 'Excluded archived PAR',
    ], [
        'period_utilized_amount' => '888.00',
        'utilized_amount' => '888.00',
    ]);

    $monitoring = $this->actingAs($user)
        ->getJson('/api/agency/analytics/project-reports/overview?report_type=project-accomplishment')
        ->assertOk()
        ->json('data.monitoring');

    expect($monitoring['counting']['research_version_count'])->toBe(4)
        ->and($monitoring['counting']['logical_report_count'])->toBe(2)
        ->and($monitoring['par']['period_financial']['utilized_amount'])->toBe('666.00')
        ->and($monitoring['par']['cumulative_financial_latest_by_project']['utilized_amount'])->toBe('444.00');
});
