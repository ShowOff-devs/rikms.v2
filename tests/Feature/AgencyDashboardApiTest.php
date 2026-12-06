<?php

use App\Models\Agency;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\Role;
use App\Models\User;

function agencyDashboardAgency(string $slug): Agency
{
    return Agency::create([
        'slug' => $slug,
        'name' => str($slug)->replace('-', ' ')->title()->toString(),
        'short_name' => str($slug)->upper()->limit(12, '')->toString(),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

function agencyDashboardAdmin(Agency $agency): User
{
    $role = Role::updateOrCreate(
        ['slug' => 'agency_admin'],
        [
            'name' => 'Agency Admin',
            'display_name' => 'Agency Admin',
            'is_system' => true,
            'is_active' => true,
        ],
    );

    $user = User::factory()->create([
        'agency_id' => $agency->id,
        'role' => 'agency_admin',
        'status' => 'active',
    ]);
    $user->roles()->syncWithoutDetaching([
        $role->id => ['assigned_at' => now()],
    ]);

    return $user;
}

function agencyDashboardResearch(
    Agency $agency,
    User $uploader,
    string $title,
    string $status,
    int $publicationYear,
    string $category,
): Research {
    return Research::create([
        'slug' => str($title)->slug()->append('-'.str()->random(6))->toString(),
        'agency_id' => $agency->id,
        'uploaded_by' => $uploader->id,
        'title' => $title,
        'abstract' => 'Agency dashboard regression record.',
        'authors' => ['Dashboard Tester'],
        'publication_year' => $publicationYear,
        'category' => $category,
        'sdgs' => ['SDG 16'],
        'keywords' => ['dashboard'],
        'status' => $status,
        'access_level' => 'restricted',
    ]);
}

function agencyDashboardHighlightFile(
    Research $research,
    int $agencyId,
    int $uploaderId,
    string $name,
): ResearchFile {
    $highlight = $research->reportHighlights()->firstOrCreate(
        ['title' => 'Dashboard highlight'],
        [
            'description' => 'Evidence used by the dashboard regression test.',
            'is_featured' => true,
            'sort_order' => 0,
        ],
    );

    return ResearchFile::create([
        'research_id' => $research->id,
        'report_highlight_id' => $highlight->id,
        'agency_id' => $agencyId,
        'uploaded_by' => $uploaderId,
        'original_name' => $name,
        'stored_name' => $name,
        'disk' => 'local',
        'path' => "research/{$research->id}/{$name}",
        'mime_type' => 'application/pdf',
        'extension' => 'pdf',
        'size_bytes' => 1024,
        'checksum' => hash('sha256', $name),
        'file_type' => 'report_highlight',
        'visibility' => 'private',
        'access_level' => 'restricted',
        'status' => 'active',
    ]);
}

test('agency dashboard returns scoped statistics charts and highlight files', function () {
    $agency = agencyDashboardAgency('dashboard-owner');
    $otherAgency = agencyDashboardAgency('dashboard-other');
    $admin = agencyDashboardAdmin($agency);
    $otherAdmin = agencyDashboardAdmin($otherAgency);

    $published = agencyDashboardResearch($agency, $admin, 'Owned Published Research', 'published', 2025, 'Governance');
    agencyDashboardResearch($agency, $admin, 'Owned Draft Research', 'draft', 2026, 'Science');
    $otherResearch = agencyDashboardResearch($otherAgency, $otherAdmin, 'Other Agency Secret Research', 'published', 1999, 'Confidential');

    agencyDashboardHighlightFile($published, $agency->id, $admin->id, 'owned-evidence.pdf');
    agencyDashboardHighlightFile($published, $otherAgency->id, $otherAdmin->id, 'cross-agency-secret.pdf');
    agencyDashboardHighlightFile($otherResearch, $otherAgency->id, $otherAdmin->id, 'other-agency-evidence.pdf');

    $response = $this->actingAs($admin)
        ->getJson('/api/agency/dashboard')
        ->assertOk()
        ->assertJsonPath('message', 'Agency dashboard retrieved.')
        ->assertJsonPath('data.metrics.total_research', 2)
        ->assertJsonPath('data.metrics.published_research', 1)
        ->assertJsonPath('data.metrics.draft_research', 1)
        ->assertJsonPath('data.metrics.submitted_research', 0)
        ->assertJsonPath('data.metrics.under_review_research', 0)
        ->assertJsonPath('data.research_status_counts.published', 1)
        ->assertJsonPath('data.research_status_counts.draft', 1)
        ->assertJsonCount(2, 'data.research_by_year')
        ->assertJsonCount(2, 'data.research_by_category')
        ->assertJsonCount(2, 'data.recent_research')
        ->assertJsonFragment(['original_name' => 'owned-evidence.pdf'])
        ->assertJsonMissing(['title' => 'Other Agency Secret Research'])
        ->assertJsonMissing(['year' => 1999])
        ->assertJsonMissing(['category' => 'Confidential'])
        ->assertJsonMissing(['original_name' => 'cross-agency-secret.pdf'])
        ->assertJsonMissing(['original_name' => 'other-agency-evidence.pdf']);

    expect(collect($response->json('data.recent_research'))->pluck('agency_id')->unique()->all())
        ->toBe([$agency->id]);
});

test('agency dashboard returns empty statistics and charts for an agency with no research', function () {
    $agency = agencyDashboardAgency('dashboard-empty');
    $otherAgency = agencyDashboardAgency('dashboard-populated');
    $admin = agencyDashboardAdmin($agency);
    $otherAdmin = agencyDashboardAdmin($otherAgency);
    agencyDashboardResearch($otherAgency, $otherAdmin, 'Invisible Other Agency Research', 'published', 2026, 'Health');

    $this->actingAs($admin)
        ->getJson('/api/agency/dashboard')
        ->assertOk()
        ->assertJsonPath('data.metrics.total_research', 0)
        ->assertJsonPath('data.metrics.published_research', 0)
        ->assertJsonPath('data.metrics.draft_research', 0)
        ->assertJsonPath('data.metrics.submitted_research', 0)
        ->assertJsonPath('data.metrics.under_review_research', 0)
        ->assertJsonPath('data.research_status_counts', [])
        ->assertJsonPath('data.research_by_year', [])
        ->assertJsonPath('data.research_by_category', [])
        ->assertJsonPath('data.recent_research', []);
});
