<?php

use App\Models\Agency;
use App\Models\Role;
use App\Models\User;

function monitoringAgency(string $slug): Agency
{
    return Agency::create([
        'slug' => $slug.'-'.str()->random(6),
        'name' => str($slug)->headline()->toString(),
        'short_name' => str($slug)->upper()->limit(12, '')->toString(),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

function monitoringUser(Agency $agency): User
{
    $user = User::factory()->create(['agency_id' => $agency->id, 'role' => 'agency_admin', 'status' => 'active']);
    $role = Role::updateOrCreate(['slug' => 'agency_admin'], [
        'name' => 'Agency Admin', 'display_name' => 'Agency Admin', 'is_system' => true, 'is_active' => true,
    ]);
    $user->roles()->syncWithoutDetaching([$role->id => ['assigned_at' => now()]]);

    return $user;
}

function monitoringPayload(): array
{
    return [
        'title' => 'Quarterly Monitoring PAR',
        'category' => 'Project Accomplishment Report',
        'publication_year' => (int) now()->year,
        'report_details' => [
            'reporting_period' => 'Q2',
            'period_start_date' => now()->startOfQuarter()->toDateString(),
            'period_end_date' => now()->endOfQuarter()->toDateString(),
            'period_allotted_budget' => 500,
            'period_released_amount' => 400,
            'period_obligated_amount' => 350,
            'period_utilized_amount' => 300,
        ],
        'performance_items' => [[
            'project_name' => 'Train implementers',
            'target_numeric_value' => 10,
            'actual_numeric_value' => 12,
            'cumulative_target_value' => 20,
            'cumulative_actual_value' => 22,
            'unit' => 'people',
            'variance_explanation' => 'Two additional implementers attended.',
        ]],
        'par_issues' => [[
            'description' => 'Procurement lead time',
            'impact' => 'Delayed field deployment',
            'status' => 'monitoring',
        ]],
        'par_corrective_actions' => [[
            'description' => 'Use framework agreement',
            'owner' => 'Project manager',
            'due_date' => now()->addMonth()->toDateString(),
            'status' => 'in-progress',
        ]],
        'par_next_period_activities' => [[
            'activity' => 'Deploy equipment',
            'target_value' => 5,
            'target_unit' => 'sites',
            'due_date' => now()->addQuarter()->toDateString(),
        ]],
    ];
}

test('PAR monitoring draft persists and reloads structured values', function () {
    $user = monitoringUser(monitoringAgency('par-monitoring'));

    $response = $this->actingAs($user)
        ->postJson('/api/agency/research/reports/project-accomplishment', monitoringPayload())
        ->assertCreated()
        ->assertJsonPath('data.par_monitoring.period_utilized_amount', '300.00')
        ->assertJsonPath('data.par_monitoring.performance_items.0.physical_variance', '2.0000')
        ->assertJsonPath('data.par_monitoring.issues.0.status', 'monitoring')
        ->assertJsonPath('data.par_monitoring.corrective_actions.0.owner', 'Project manager')
        ->assertJsonPath('data.par_monitoring.next_period_activities.0.target_unit', 'sites');

    $researchId = $response->json('data.id');
    $this->assertDatabaseHas('par_issues', ['research_id' => $researchId, 'description' => 'Procurement lead time']);
    $this->assertDatabaseHas('research_performance_items', ['research_id' => $researchId, 'physical_variance' => 2]);
});

test('PAR monitoring retries replace collections without duplicates', function () {
    $user = monitoringUser(monitoringAgency('par-monitoring-retry'));
    $created = $this->actingAs($user)->postJson('/api/agency/research/reports/project-accomplishment', monitoringPayload())->assertCreated();
    $id = $created->json('data.id');
    $payload = monitoringPayload();
    $payload['expected_draft_version'] = $created->json('data.report_detail.draft_version');

    $updated = $this->actingAs($user)->patchJson("/api/agency/research/{$id}", $payload)->assertOk();
    expect($updated->json('data.par_monitoring.issues'))->toHaveCount(1);
    $this->assertDatabaseCount('par_issues', 1);
    $this->assertDatabaseCount('par_corrective_actions', 1);
    $this->assertDatabaseCount('par_next_period_activities', 1);
});

test('invalid foreign monitoring IDs roll back the full draft update', function () {
    $user = monitoringUser(monitoringAgency('par-monitoring-rollback'));
    $created = $this->actingAs($user)->postJson('/api/agency/research/reports/project-accomplishment', monitoringPayload())->assertCreated();
    $id = $created->json('data.id');

    $this->actingAs($user)->patchJson("/api/agency/research/{$id}", [
        'title' => 'Must roll back',
        'expected_draft_version' => $created->json('data.report_detail.draft_version'),
        'par_issues' => [['id' => 999999, 'description' => 'Foreign issue']],
    ])->assertUnprocessable();

    $this->assertDatabaseMissing('research', ['id' => $id, 'title' => 'Must roll back']);
    $this->assertDatabaseHas('research', ['id' => $id, 'title' => 'Quarterly Monitoring PAR']);
});

test('PAR monitoring update remains agency scoped and concurrency protected', function () {
    $owner = monitoringUser(monitoringAgency('par-monitoring-owner'));
    $outsider = monitoringUser(monitoringAgency('par-monitoring-outsider'));
    $created = $this->actingAs($owner)->postJson('/api/agency/research/reports/project-accomplishment', monitoringPayload())->assertCreated();
    $id = $created->json('data.id');

    $this->actingAs($outsider)->patchJson("/api/agency/research/{$id}", monitoringPayload())->assertForbidden();
    $this->actingAs($owner)->patchJson("/api/agency/research/{$id}", [
        'title' => 'Stale update', 'expected_draft_version' => 0,
    ])->assertStatus(409);
});

test('Terminal Report responses do not gain the PAR monitoring contract', function () {
    $user = monitoringUser(monitoringAgency('terminal-par-isolation'));

    $created = $this->actingAs($user)->postJson('/api/agency/research/reports/terminal-report', [
        'title' => 'Terminal isolation',
        'category' => 'Terminal Report',
        'publication_year' => (int) now()->year,
        'report_details' => [
            'reporting_period' => 'Final',
            'period_start_date' => now()->startOfYear()->toDateString(),
            'period_allotted_budget' => 500,
        ],
        'performance_items' => [[
            'project_name' => 'Final output',
            'target_numeric_value' => 10,
            'actual_numeric_value' => 12,
            'cumulative_target_value' => 20,
            'cumulative_actual_value' => 22,
            'variance_explanation' => 'PAR-only value',
        ]],
        'par_issues' => [['description' => 'Must not persist']],
    ])->assertCreated()->assertJsonMissingPath('data.par_monitoring');

    $researchId = $created->json('data.id');
    $this->assertDatabaseHas('research_report_details', [
        'research_id' => $researchId,
        'period_start_date' => null,
        'period_allotted_budget' => null,
    ]);
    $this->assertDatabaseHas('research_performance_items', [
        'research_id' => $researchId,
        'cumulative_target_value' => null,
        'cumulative_actual_value' => null,
        'physical_variance' => null,
        'variance_explanation' => null,
    ]);
    $this->assertDatabaseMissing('par_issues', ['research_id' => $researchId]);
});
