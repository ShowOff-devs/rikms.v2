<?php

use App\Models\Agency;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\ResearchPerformanceItem;
use App\Models\ResearchReportDetail;
use App\Models\ResearchReportHighlight;
use App\Models\Role;
use App\Models\User;
use App\Services\Analytics\ProjectReportAnalyticsService;
use App\Services\Reports\DocumentTypeResolver;
use App\Support\DocumentTypes;

function classificationAgency(string $suffix): Agency
{
    return Agency::create([
        'slug' => "classification-{$suffix}-".str()->random(6),
        'name' => "Classification {$suffix}",
        'short_name' => str($suffix)->upper()->limit(12, '')->toString(),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

function classificationUser(Agency $agency): User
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

function legacyClassificationResearch(Agency $agency, User $user, string $suffix, ?string $category): Research
{
    return Research::create([
        'slug' => "classification-{$suffix}-".str()->random(6),
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'title' => "Classification {$suffix}",
        'abstract' => 'Legacy classification compatibility fixture.',
        'authors' => ['Classification Tester'],
        'publication_year' => 2026,
        'category' => $category,
        'document_type' => null,
        'status' => 'draft',
        'access_level' => 'restricted',
    ]);
}

function classificationFile(Research $research, User $user, string $fileType): ResearchFile
{
    return ResearchFile::create([
        'research_id' => $research->id,
        'agency_id' => $research->agency_id,
        'uploaded_by' => $user->id,
        'original_name' => "{$fileType}.pdf",
        'stored_name' => "{$fileType}.pdf",
        'disk' => 'local',
        'path' => "classification/{$research->id}/{$fileType}.pdf",
        'mime_type' => 'application/pdf',
        'extension' => 'pdf',
        'size_bytes' => 100,
        'checksum' => hash('sha256', "{$research->id}:{$fileType}"),
        'file_type' => $fileType,
        'visibility' => 'private',
        'access_level' => 'restricted',
        'status' => 'active',
        'uploaded_at' => now(),
    ]);
}

test('document-specific creation routes assign immutable server-authoritative types', function () {
    $agency = classificationAgency('creation');
    $user = classificationUser($agency);

    $terminal = $this->actingAs($user)
        ->postJson('/api/agency/research/reports/terminal-report', [
            'title' => 'Explicit Terminal Report',
            'category' => 'A misleading ordinary category',
        ])
        ->assertCreated()
        ->assertJsonPath('data.document_type', DocumentTypes::TERMINAL_REPORT)
        ->json('data.id');

    $this->actingAs($user)
        ->patchJson("/api/agency/research/{$terminal}", [
            'document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('document_type');

    expect(Research::findOrFail($terminal)->document_type)->toBe(DocumentTypes::TERMINAL_REPORT);

    $this->actingAs($user)
        ->postJson('/api/agency/research/reports/project-accomplishment', [
            'title' => 'Forged PAR',
            'document_type' => DocumentTypes::TERMINAL_REPORT,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('document_type');

    $this->actingAs($user)
        ->postJson('/api/agency/research', [
            'title' => 'Explicit Research Study',
            'category' => 'Research Study',
        ])
        ->assertCreated()
        ->assertJsonPath('data.document_type', DocumentTypes::RESEARCH_STUDY);

    $this->actingAs($user)
        ->postJson('/api/agency/research', [
            'title' => 'Report through generic route',
            'category' => 'Terminal Report',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('document_type');
});

test('explicit classification controls draft route isolation even when category is contradictory', function () {
    $agency = classificationAgency('route');
    $user = classificationUser($agency);
    $research = legacyClassificationResearch($agency, $user, 'explicit-route', 'Project Accomplishment Report');
    $research->update(['document_type' => DocumentTypes::TERMINAL_REPORT]);

    $this->actingAs($user)
        ->get("/agency/upload/terminal-report/{$research->id}")
        ->assertOk();

    $this->actingAs($user)
        ->get("/agency/upload/project-accomplishment/{$research->id}")
        ->assertNotFound();
});

test('legacy classification resolves only unambiguous evidence and fails safely on contradictions', function () {
    $agency = classificationAgency('legacy');
    $user = classificationUser($agency);
    $resolver = app(DocumentTypeResolver::class);

    $terminal = legacyClassificationResearch($agency, $user, 'legacy-terminal', 'Terminal Report');
    expect($resolver->resolve($terminal))->toBe(DocumentTypes::TERMINAL_REPORT);

    $fileOnlyPar = legacyClassificationResearch($agency, $user, 'legacy-par-file', 'Uncategorized');
    classificationFile($fileOnlyPar, $user, DocumentTypes::PROJECT_ACCOMPLISHMENT);
    expect($resolver->resolve($fileOnlyPar->fresh()))->toBe(DocumentTypes::PROJECT_ACCOMPLISHMENT);

    $ambiguous = legacyClassificationResearch($agency, $user, 'legacy-ambiguous', 'Terminal Report');
    classificationFile($ambiguous, $user, DocumentTypes::PROJECT_ACCOMPLISHMENT);

    expect($resolver->resolve($ambiguous->fresh()))->toBeNull()
        ->and($resolver->inspect($ambiguous->fresh())['ambiguous'])->toBeTrue();

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$ambiguous->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('document_type');
});

test('PAR and Terminal Report submission contracts enforce independent reporting periods', function () {
    $agency = classificationAgency('validation');
    $user = classificationUser($agency);

    $terminal = $this->actingAs($user)
        ->postJson('/api/agency/research/reports/terminal-report', [
            'title' => 'Terminal with quarterly period',
            'report_details' => ['reporting_period' => 'Q2'],
        ])
        ->assertCreated()
        ->json('data');

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$terminal['id']}/submit", [
            'expected_draft_version' => $terminal['report_detail']['draft_version'],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sections.details.reportingPeriod')
        ->assertJsonFragment(['Terminal Reports must use the Final reporting period.']);

    $par = $this->actingAs($user)
        ->postJson('/api/agency/research/reports/project-accomplishment', [
            'title' => 'PAR with final period',
            'report_details' => ['reporting_period' => 'Final'],
        ])
        ->assertCreated()
        ->json('data');

    $this->actingAs($user)
        ->postJson("/api/agency/research/{$par['id']}/submit", [
            'expected_draft_version' => $par['report_detail']['draft_version'],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sections.details.reportingPeriod')
        ->assertJsonFragment(['PAR reporting period must be Q1, Q2, Q3, Q4, or Annual.']);
});

test('classification audit command is dry-run and reports ambiguous records', function () {
    $agency = classificationAgency('audit');
    $user = classificationUser($agency);
    $ambiguous = legacyClassificationResearch($agency, $user, 'audit-ambiguous', 'Terminal Report');
    classificationFile($ambiguous, $user, DocumentTypes::PROJECT_ACCOMPLISHMENT);

    $before = $ambiguous->fresh()->toArray();

    $this->artisan('rikms:report-classification-audit', ['--json' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('"ambiguous-legacy": 1');

    expect($ambiguous->fresh()->toArray())->toBe($before);
});

test('report analytics prefer explicit classification while retaining legacy records', function () {
    $agency = classificationAgency('analytics');
    $user = classificationUser($agency);
    $explicitTerminal = legacyClassificationResearch($agency, $user, 'analytics-explicit', 'Project Accomplishment Report');
    $explicitTerminal->update(['document_type' => DocumentTypes::TERMINAL_REPORT]);
    $legacyTerminal = legacyClassificationResearch($agency, $user, 'analytics-legacy', 'Terminal Report');

    $ids = app(ProjectReportAnalyticsService::class)
        ->records(['report_type' => DocumentTypes::TERMINAL_REPORT], $agency->id)
        ->getCollection()
        ->pluck('id')
        ->all();

    expect($ids)->toContain($explicitTerminal->id, $legacyTerminal->id);

    $parIds = app(ProjectReportAnalyticsService::class)
        ->records(['report_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT], $agency->id)
        ->getCollection()
        ->pluck('id')
        ->all();

    expect($parIds)->not->toContain($explicitTerminal->id);
});

test('report domain relationships work for explicit and legacy null classifications', function () {
    $agency = classificationAgency('relationships');
    $user = classificationUser($agency);

    $explicit = legacyClassificationResearch($agency, $user, 'relationships-explicit', 'Misleading legacy label');
    $explicit->update(['document_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT]);
    $legacy = legacyClassificationResearch($agency, $user, 'relationships-legacy', 'Project Accomplishment Report');

    foreach ([$explicit, $legacy] as $index => $research) {
        ResearchReportDetail::create([
            'research_id' => $research->id,
            'reporting_period' => 'Q'.($index + 1),
            'draft_version' => $index + 1,
        ]);
        ResearchPerformanceItem::create([
            'research_id' => $research->id,
            'project_name' => "Relationship output {$index}",
            'sort_order' => 0,
        ]);
        $highlight = ResearchReportHighlight::create([
            'research_id' => $research->id,
            'title' => "Relationship highlight {$index}",
            'description' => str_repeat('Relationship verification. ', 2),
            'sort_order' => 0,
        ]);
        $file = classificationFile($research, $user, DocumentTypes::PROJECT_ACCOMPLISHMENT);
        $file->update(['report_highlight_id' => $highlight->id]);
    }

    foreach ([$explicit->fresh(), $legacy->fresh()] as $research) {
        $research->load(['reportDetail', 'performanceItems', 'reportHighlights.files']);

        expect($research->reportDetail)->not->toBeNull()
            ->and($research->reportDetail->research->is($research))->toBeTrue()
            ->and($research->performanceItems)->toHaveCount(1)
            ->and($research->performanceItems->first()->research->is($research))->toBeTrue()
            ->and($research->reportHighlights)->toHaveCount(1)
            ->and($research->reportHighlights->first()->research->is($research))->toBeTrue()
            ->and($research->reportHighlights->first()->files)->toHaveCount(1)
            ->and($research->reportHighlights->first()->files->first()->research->is($research))->toBeTrue();
    }

    $resolver = app(DocumentTypeResolver::class);

    expect($resolver->resolve($explicit->fresh()))->toBe(DocumentTypes::PROJECT_ACCOMPLISHMENT)
        ->and($resolver->inspect($explicit->fresh())['source'])->toBe('explicit')
        ->and($legacy->fresh()->document_type)->toBeNull()
        ->and($resolver->resolve($legacy->fresh()))->toBe(DocumentTypes::PROJECT_ACCOMPLISHMENT)
        ->and($resolver->inspect($legacy->fresh())['source'])->toBe('legacy');

    $relatedIds = app(ProjectReportAnalyticsService::class)
        ->records(['report_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT], $agency->id)
        ->getCollection()
        ->pluck('id')
        ->all();

    expect($relatedIds)->toContain($explicit->id, $legacy->id);
});
