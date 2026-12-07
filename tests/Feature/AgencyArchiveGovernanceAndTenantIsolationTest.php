<?php

use App\Models\AccessRequest;
use App\Models\Agency;
use App\Models\ArchiveRecord;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\ResearchReportHighlight;
use App\Models\Role;
use App\Models\User;
use App\Services\RequiredAuditWriter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

function governanceAgency(string $suffix): Agency
{
    return Agency::create([
        'slug' => 'governance-'.$suffix,
        'name' => 'Governance '.str($suffix)->headline(),
        'short_name' => str($suffix)->upper()->toString(),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

test('archive lists every authorized page with stable ties and archive year filters', function () {
    $agency = governanceAgency('archive-pages');
    $owner = governanceUser($agency, 'archive-pages@example.test');
    $foreignAgency = governanceAgency('archive-pages-foreign');
    $foreign = governanceUser($foreignAgency, 'archive-pages-foreign@example.test');
    $base = governanceResearch($agency, $owner, 'archive-page-seed')->getAttributes();
    unset($base['id']);
    $rows = collect(range(1, 107))->map(fn (int $i) => [
        ...$base,
        'slug' => 'archive-page-'.$i, 'title' => 'Archive page '.$i,
        'status' => 'archived', 'archived_at' => $i === 1 ? '2018-06-10 00:00:00' : '2032-01-01 00:00:00',
    ]);
    DB::table('research')->insert($rows->all());
    governanceArchivedResearch($foreignAgency, $foreign, 'hidden-archive');

    $this->actingAs($owner);
    $first = $this->getJson('/api/agency/archive/research?per_page=100')->assertOk()
        ->assertJsonPath('meta.pagination.total', 107)->assertJsonPath('meta.years', [2032, 2018])
        ->assertJsonCount(100, 'data')->json('data');
    $second = $this->getJson('/api/agency/archive/research?page=2&per_page=100')->assertOk()
        ->assertJsonCount(7, 'data')->json('data');
    expect(array_intersect(array_column($first, 'id'), array_column($second, 'id')))->toBe([]);
    $this->getJson('/api/agency/archive/research?year=2018&keyword=Archive%20page')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Archive page 1');
    $this->getJson('/api/agency/archive/research?sort=id&per_page=101')->assertUnprocessable();
});

test('the active repository searches and counts across pages within the agency', function () {
    $agency = governanceAgency('repository-pages');
    $owner = governanceUser($agency, 'repository-pages@example.test');
    $foreignAgency = governanceAgency('repository-foreign');
    $foreign = governanceUser($foreignAgency, 'repository-foreign@example.test');
    $approved = governanceResearch($agency, $owner, 'older-approved', 'approved');
    $approved->update([
        'publication_year' => null, 'authors' => ['Maria Cruz'], 'sdgs' => ['SDG 4'],
        'category' => 'Terminal Report',
    ]);
    $base = governanceResearch($agency, $owner, 'repository-seed')->getAttributes();
    unset($base['id']);
    DB::table('research')->insert(collect(range(1, 100))->map(fn (int $i) => [
        ...$base,
        'slug' => 'repository-page-'.$i, 'title' => 'Repository page '.$i,
    ])->all());
    governanceResearch($foreignAgency, $foreign, 'foreign-approved', 'approved');
    governanceResearch($agency, $owner, 'published-repository', 'published');
    governanceArchivedResearch($agency, $owner, 'hidden-repository');

    $this->actingAs($owner);
    $url = '/api/agency/research/repository';
    $first = $this->getJson($url.'?per_page=100')->assertOk()
        ->assertJsonCount(100, 'data')
        ->assertJsonPath('meta.pagination.total', 103)
        ->assertJsonPath('meta.facets.years.2026', 102)
        ->assertJsonPath('meta.analytics.counts.statuses.published', 1)->json('data');
    $second = $this->getJson($url.'?page=2&per_page=100')->assertOk()
        ->assertJsonCount(3, 'data')->json('data');
    expect(array_column($first, 'id'))->not->toContain($approved->id)
        ->and(array_column($second, 'id'))->toContain($approved->id);
    $this->getJson($url.'?status=approved&search=Maria%20Cruz&document_type=terminal-report&sdg=SDG%204')
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $approved->id)
        ->assertJsonPath('data.0.publication_year', null)
        ->assertJsonPath('data.0.capabilities.can_update', false)
        ->assertJsonPath('data.0.capabilities.can_archive', false)
        ->assertJsonPath('meta.analytics.total', 1)
        ->assertJsonPath('meta.facets.statuses.draft', 101);
    $this->getJson($url.'?status=draft&sort=title-asc')->assertOk()
        ->assertJsonPath('data.0.capabilities.can_archive', true);
    $this->getJson($url.'?status=published')->assertOk()
        ->assertJsonPath('data.0.capabilities.can_create_revision', true);
});

test('archive activity persists across requests and suppresses foreign and system audit data', function () {
    $agency = governanceAgency('activity-owner');
    $owner = governanceUser($agency, 'activity-owner@example.test');
    $foreignAgency = governanceAgency('activity-foreign');
    $foreign = governanceUser($foreignAgency, 'activity-foreign@example.test');
    $research = governanceResearch($agency, $owner, 'activity-report');
    $other = governanceResearch($foreignAgency, $foreign, 'activity-other');

    $this->actingAs($owner);
    $this->postJson("/api/agency/research/{$research->id}/archive")->assertOk();
    $this->postJson("/api/agency/research/{$research->id}/restore")->assertOk();
    $this->postJson("/api/agency/research/{$research->id}/archive")->assertOk();
    $this->deleteJson("/api/agency/research/{$research->id}/archive")->assertOk();
    $this->actingAs($foreign)->postJson("/api/agency/research/{$other->id}/archive")->assertOk();
    AuditLog::create([
        'agency_id' => $agency->id, 'auditable_type' => $research->getMorphClass(),
        'auditable_id' => $research->id, 'event' => 'admin.research.archived', 'created_at' => now(),
        'metadata' => ['private' => 'not-visible-to-agencies'],
    ]);

    $this->actingAs($owner);
    $this->getJson('/api/agency/archive/activity?per_page=2')->assertOk()
        ->assertJsonPath('meta.pagination.total', 4)->assertJsonPath('data.0.event', 'agency.research.deleted')
        ->assertJsonPath('data.0.actor_name', $owner->name)->assertJsonPath('data.0.scope', 'agency')
        ->assertJsonMissingPath('data.0.metadata');
    $this->getJson('/api/agency/archive/activity?per_page=2&page=2')->assertOk()
        ->assertJsonPath('data.0.event', 'agency.research.restored')
        ->assertJsonPath('data.1.event', 'agency.research.archived');
});

test('agency analytics classifies legacy evidence in SQL before the dashboard cap', function () {
    $agency = governanceAgency('analytics-cap');
    $owner = governanceUser($agency, 'analytics-cap@example.test');
    $foreignAgency = governanceAgency('analytics-cap-foreign');
    $foreign = governanceUser($foreignAgency, 'analytics-cap-foreign@example.test');
    $match = governanceResearch($agency, $owner, 'legacy-report');
    $match->forceFill(['category' => 'Historical TERMINAL REPORT', 'status' => 'approved', 'created_at' => '2020-01-01'])->save();
    $explicit = governanceResearch($agency, $owner, 'explicit-report', 'approved');
    $explicit->update(['document_type' => 'terminal-report', 'category' => 'Project Accomplishment']);
    $ambiguous = governanceResearch($agency, $owner, 'ambiguous-report');
    $ambiguous->update(['category' => 'Terminal Report / Project Accomplishment']);
    $fileOnly = governanceResearch($agency, $owner, 'file-evidence', 'approved');
    governanceFile($fileOnly, $agency, $owner, 'file-evidence')->update(['file_type' => 'terminal-report']);
    governanceResearch($foreignAgency, $foreign, 'foreign-report')->update(['category' => 'Terminal Report']);
    $base = governanceResearch($agency, $owner, 'analytics-seed')->getAttributes();
    unset($base['id']);
    foreach (array_chunk(range(1, 5002), 150) as $batch) {
        DB::table('research')->insert(array_map(fn ($i) => [
            ...$base, 'slug' => 'cap-fixture-'.$i, 'created_at' => '2025-01-01', 'status' => 'approved',
        ], $batch));
    }

    $this->actingAs($owner);
    DB::enableQueryLog();
    $start = hrtime(true);
    $response = $this->getJson('/api/agency/analytics?documentType=Terminal%20Report&status=approved&year=2026');
    $milliseconds = (hrtime(true) - $start) / 1e6;
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    $response->assertOk()->assertJsonCount(3, 'data.records');
    expect(array_column($response->json('data.records'), 'id'))->toContain((string) $match->id);
    $this->getJson('/api/agency/analytics?documentType=Unclassified')->assertOk()->assertJsonCount(1, 'data.records');
    $this->getJson('/api/agency/analytics?documentType=Terminal%20Report&status=denied')->assertOk()->assertJsonCount(0, 'data.records');
    $this->getJson('/api/agency/analytics?documentType=Research%20Study')->assertUnprocessable();
    $this->getJson('/api/agency/analytics?documentType='.urlencode("Terminal Report' OR 1=1"))->assertUnprocessable();

    if (DB::getDriverName() === 'mysql') {
        $capped = collect($queries)->first(fn ($query) => str_contains($query['query'], 'limit 5001') && str_contains($query['query'], 'research_files'));
        expect($capped)->not->toBeNull();
        $plan = DB::select('EXPLAIN '.$capped['query'], $capped['bindings']);
        echo sprintf("\nAA-11 synthetic matched request: %d queries, %.1f ms. EXPLAIN: %s\n", count($queries), $milliseconds, json_encode(array_map(
            fn ($step) => ['table' => $step->table, 'access' => $step->type, 'key' => $step->key, 'rows' => $step->rows, 'extra' => $step->Extra],
            $plan,
        )));
    }
});

function governanceUser(Agency $agency, string $email): User
{
    $role = Role::updateOrCreate(
        ['slug' => 'agency_admin'],
        ['name' => 'Agency Admin', 'display_name' => 'Agency Admin', 'is_system' => true, 'is_active' => true],
    );

    foreach (['archive.manage', 'archive.restore'] as $slug) {
        $permission = Permission::updateOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'module' => 'archive'],
        );
        $role->permissions()->syncWithoutDetaching([$permission->id]);
    }

    $user = User::factory()->create([
        'agency_id' => $agency->id,
        'email' => $email,
        'role' => 'agency_admin',
        'status' => 'active',
    ]);
    $user->roles()->syncWithoutDetaching([$role->id => ['assigned_at' => now()]]);

    return $user;
}

function governanceSuperAdmin(string $email): User
{
    $role = Role::updateOrCreate(
        ['slug' => 'super_admin'],
        ['name' => 'Super Admin', 'display_name' => 'Super Admin', 'is_system' => true, 'is_active' => true],
    );
    $user = User::factory()->create([
        'agency_id' => null,
        'email' => $email,
        'role' => 'super_admin',
        'status' => 'active',
    ]);
    $user->roles()->syncWithoutDetaching([$role->id => ['assigned_at' => now()]]);
    $user->forceFill([
        'two_factor_secret' => encrypt('governance-test-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['governance-recovery-code'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return $user;
}

function governanceResearch(Agency $agency, User $user, string $suffix, string $status = 'draft'): Research
{
    return Research::create([
        'slug' => 'governance-'.$suffix,
        'agency_id' => $agency->id,
        'uploaded_by' => $user->id,
        'title' => 'Governance '.$suffix,
        'abstract' => 'Archive and tenant isolation fixture.',
        'authors' => ['RIKMS Test'],
        'publication_year' => 2026,
        'category' => 'Governance',
        'status' => $status,
        'access_level' => 'restricted',
    ]);
}

function governanceArchivedResearch(
    Agency $agency,
    User $owner,
    string $suffix,
    string $previousStatus = 'draft',
    ?array $metadata = null,
): array {
    $research = governanceResearch($agency, $owner, $suffix, 'archived');
    $research->update([
        'archived_at' => now(),
        'archived_by' => $owner->id,
        'archive_reason' => 'Governance fixture.',
    ]);
    $archive = ArchiveRecord::create([
        'archivable_type' => $research->getMorphClass(),
        'archivable_id' => $research->id,
        'archived_by' => $owner->id,
        'reason' => 'Governance fixture.',
        'metadata' => $metadata ?? ['previous_status' => $previousStatus, 'scope' => 'agency'],
        'archived_at' => now(),
    ]);

    return [$research, $archive];
}

function governanceFile(Research $research, Agency $agency, User $uploader, string $suffix, ?int $highlightId = null): ResearchFile
{
    return ResearchFile::create([
        'research_id' => $research->id,
        'report_highlight_id' => $highlightId,
        'agency_id' => $agency->id,
        'uploaded_by' => $uploader->id,
        'original_name' => $suffix.'.pdf',
        'stored_name' => $suffix.'.pdf',
        'disk' => 'local',
        'path' => 'governance/'.$suffix.'.pdf',
        'mime_type' => 'application/pdf',
        'extension' => 'pdf',
        'size_bytes' => 20,
        'checksum' => hash('sha256', $suffix),
        'file_type' => 'research_document',
        'visibility' => 'private',
        'access_level' => 'restricted',
        'status' => 'active',
        'uploaded_at' => now(),
    ]);
}

test('agency archive authority is ledger based and fails closed across agencies and moderation states', function () {
    $agencyA = governanceAgency('authority-a');
    $agencyB = governanceAgency('authority-b');
    $adminA = governanceUser($agencyA, 'authority-a@example.test');
    $adminB = governanceUser($agencyB, 'authority-b@example.test');
    $superAdmin = governanceSuperAdmin('authority-super@example.test');

    [$ownedDraft] = governanceArchivedResearch($agencyA, $adminA, 'owned-draft');
    $this->actingAs($adminB)->postJson("/api/agency/research/{$ownedDraft->id}/restore")->assertForbidden();

    foreach (['submitted', 'approved'] as $status) {
        [$moderated] = governanceArchivedResearch($agencyA, $adminA, 'forbidden-'.$status, $status);
        $this->actingAs($adminA)->postJson("/api/agency/research/{$moderated->id}/restore")->assertForbidden();
        $this->actingAs($adminA)->deleteJson("/api/agency/research/{$moderated->id}/archive")->assertForbidden();
    }

    [$missingScope] = governanceArchivedResearch(
        $agencyA,
        $adminA,
        'missing-scope',
        'draft',
        ['previous_status' => 'draft'],
    );
    $this->actingAs($adminA)->postJson("/api/agency/research/{$missingScope->id}/restore")->assertForbidden();

    $adminArchived = governanceResearch($agencyA, $adminA, 'admin-published', 'archived');
    $adminArchived->update([
        'archived_at' => now(),
        'archived_by' => $superAdmin->id,
        'archive_reason' => 'Super Admin moderation.',
    ]);
    ArchiveRecord::create([
        'archivable_type' => $adminArchived->getMorphClass(),
        'archivable_id' => $adminArchived->id,
        'archived_by' => $superAdmin->id,
        'reason' => 'Super Admin moderation.',
        'metadata' => ['previous_status' => 'published', 'scope' => 'admin'],
        'archived_at' => now(),
    ]);
    $this->actingAs($adminA)->postJson("/api/agency/research/{$adminArchived->id}/restore")->assertForbidden();
    $this->actingAs($adminA)->deleteJson("/api/agency/research/{$adminArchived->id}/archive")->assertForbidden();
    $this->actingAs($superAdmin)
        ->postJson("/api/admin/research/{$adminArchived->id}/restore")
        ->assertOk()
        ->assertJsonPath('data.status', 'published');

    ArchiveRecord::create([
        'archivable_type' => $ownedDraft->getMorphClass(),
        'archivable_id' => $ownedDraft->id,
        'archived_by' => $adminA->id,
        'reason' => 'Ambiguous second ledger.',
        'metadata' => ['previous_status' => 'draft', 'scope' => 'agency'],
        'archived_at' => now(),
    ]);
    $this->actingAs($adminA)->postJson("/api/agency/research/{$ownedDraft->id}/restore")->assertForbidden();
});

test('valid agency draft and rejected archives restore', function () {
    $agency = governanceAgency('valid');
    $admin = governanceUser($agency, 'valid@example.test');

    foreach (['draft', 'rejected'] as $status) {
        [$research, $archive] = governanceArchivedResearch($agency, $admin, 'valid-'.$status, $status);
        $this->actingAs($admin)
            ->postJson("/api/agency/research/{$research->id}/restore")
            ->assertOk()
            ->assertJsonPath('data.status', $status);
        expect($archive->fresh()->restored_at)->not->toBeNull();
    }

});

test('remaining agency admin can recover archives after the original admin is removed', function () {
    $agency = governanceAgency('handover');
    $departing = governanceUser($agency, 'departing@example.test');
    $remaining = governanceUser($agency, 'remaining@example.test');
    $foreign = governanceUser(governanceAgency('handover-foreign'), 'foreign-handover@example.test');
    $superAdmin = governanceSuperAdmin('handover-super@example.test');
    $research = governanceResearch($agency, $departing, 'handover-current');
    [$legacy] = governanceArchivedResearch($agency, $departing, 'handover-legacy');

    $this->actingAs($departing)->postJson("/api/agency/research/{$research->id}/archive")->assertOk();
    $this->actingAs($superAdmin)->deleteJson("/api/admin/agency-admin-users/{$departing->id}", [
        'edit_version' => $departing->fresh()->agencyAdminEditVersion(),
    ])->assertOk();

    $this->actingAs($foreign)->postJson("/api/agency/research/{$research->id}/restore")->assertForbidden();

    foreach ([$research, $legacy] as $record) {
        $this->actingAs($remaining)->postJson("/api/agency/research/{$record->id}/restore")
            ->assertOk()->assertJsonPath('data.status', 'draft');
    }
});

test('mandatory audit failure rolls back an agency restore', function () {
    $agency = governanceAgency('audit-restore');
    $admin = governanceUser($agency, 'audit-restore@example.test');
    [$restoreTarget, $restoreLedger] = governanceArchivedResearch($agency, $admin, 'audit-restore-target');
    $audit = Mockery::mock(RequiredAuditWriter::class);
    $audit->shouldReceive('record')->once()->andThrow(new RuntimeException('forced audit failure'));
    $this->app->instance(RequiredAuditWriter::class, $audit);
    $this->withoutExceptionHandling();
    $thrown = false;

    try {
        $this->actingAs($admin)->postJson("/api/agency/research/{$restoreTarget->id}/restore");
    } catch (RuntimeException $exception) {
        $thrown = true;
        expect($exception->getMessage())->toBe('forced audit failure');
    }

    expect($thrown)->toBeTrue()
        ->and($restoreTarget->fresh()->status)->toBe('archived')
        ->and($restoreLedger->fresh()->restored_at)->toBeNull();
});

test('mandatory audit failure rolls back an agency archive deletion', function () {
    $agency = governanceAgency('audit-delete');
    $admin = governanceUser($agency, 'audit-delete@example.test');
    [$deleteTarget] = governanceArchivedResearch($agency, $admin, 'audit-delete-target');
    $audit = Mockery::mock(RequiredAuditWriter::class);
    $audit->shouldReceive('record')->once()->andThrow(new RuntimeException('forced delete audit failure'));
    $this->app->instance(RequiredAuditWriter::class, $audit);
    $this->withoutExceptionHandling();
    $thrown = false;

    try {
        $this->actingAs($admin)->deleteJson("/api/agency/research/{$deleteTarget->id}/archive");
    } catch (RuntimeException $exception) {
        $thrown = true;
        expect($exception->getMessage())->toBe('forced delete audit failure');
    }

    expect($thrown)->toBeTrue()
        ->and($deleteTarget->fresh())->not->toBeNull()
        ->and($deleteTarget->fresh()->deleted_at)->toBeNull();
});

test('agency file reads require both file and parent research agency and hide supporting mismatches', function () {
    Storage::fake('local');
    $agencyA = governanceAgency('files-a');
    $agencyB = governanceAgency('files-b');
    $adminA = governanceUser($agencyA, 'files-a@example.test');
    $adminB = governanceUser($agencyB, 'files-b@example.test');
    $researchA = governanceResearch($agencyA, $adminA, 'files-parent-a');
    $researchB = governanceResearch($agencyB, $adminB, 'files-parent-b');
    $matching = governanceFile($researchA, $agencyA, $adminA, 'matching');
    $childMismatch = governanceFile($researchA, $agencyB, $adminB, 'child-mismatch');
    $parentMismatch = governanceFile($researchB, $agencyA, $adminA, 'parent-mismatch');
    $highlight = ResearchReportHighlight::create([
        'research_id' => $researchA->id,
        'title' => 'Supporting evidence',
        'description' => 'Tenant isolation fixture.',
        'is_featured' => false,
        'sort_order' => 1,
    ]);
    $supportingMismatch = governanceFile($researchA, $agencyB, $adminB, 'supporting-mismatch', $highlight->id);
    Storage::disk('local')->put($matching->path, '%PDF matching');

    $list = $this->actingAs($adminA)->getJson('/api/agency/research-files')->assertOk();
    $ids = collect($list->json('data'))->pluck('id');
    expect($ids)->toContain($matching->id)
        ->not->toContain($childMismatch->id)
        ->not->toContain($parentMismatch->id)
        ->not->toContain($supportingMismatch->id);

    $nested = $this->actingAs($adminA)->getJson("/api/agency/research/{$researchA->id}/files")->assertOk();
    expect(collect($nested->json('data'))->pluck('id'))->toContain($matching->id)
        ->not->toContain($childMismatch->id)
        ->not->toContain($supportingMismatch->id);

    $this->actingAs($adminA)
        ->get("/api/agency/research/{$researchA->id}/files/{$childMismatch->id}/download")
        ->assertNotFound();
    $this->actingAs($adminA)
        ->get("/api/agency/research/{$researchA->id}/files/{$matching->id}/download")
        ->assertOk();
});

test('access request decisions require child and parent agency and integrity audit is identity guarded', function () {
    $agencyA = governanceAgency('requests-a');
    $agencyB = governanceAgency('requests-b');
    $adminA = governanceUser($agencyA, 'requests-a@example.test');
    $adminB = governanceUser($agencyB, 'requests-b@example.test');
    $researchA = governanceResearch($agencyA, $adminA, 'requests-parent-a');
    $researchB = governanceResearch($agencyB, $adminB, 'requests-parent-b');

    $childMismatch = AccessRequest::create([
        'research_id' => $researchA->id,
        'agency_id' => $agencyB->id,
        'requester_name' => 'Child Mismatch',
        'requester_email' => 'child-mismatch@example.test',
        'purpose' => 'Testing',
        'status' => 'pending',
        'requested_at' => now(),
    ]);
    $parentMismatch = AccessRequest::create([
        'research_id' => $researchB->id,
        'agency_id' => $agencyA->id,
        'requester_name' => 'Parent Mismatch',
        'requester_email' => 'parent-mismatch@example.test',
        'purpose' => 'Testing',
        'status' => 'pending',
        'requested_at' => now(),
    ]);

    $list = $this->actingAs($adminA)->getJson('/api/agency/access-requests')->assertOk();
    $ids = collect($list->json('data'))->pluck('id');
    expect($ids)->not->toContain($childMismatch->id)->not->toContain($parentMismatch->id);

    $this->actingAs($adminA)
        ->postJson("/api/agency/access-requests/{$childMismatch->id}/deny", ['public_denial_reason' => 'Denied'])
        ->assertForbidden();
    $this->actingAs($adminA)
        ->postJson("/api/agency/access-requests/{$parentMismatch->id}/deny", ['public_denial_reason' => 'Denied'])
        ->assertForbidden();

    expect(Artisan::call('rikms:audit-agency-tenant-integrity', [
        '--expect-database' => 'definitely-not-'.DB::connection()->getDatabaseName(),
    ]))->toBe(1);
    expect(Artisan::call('rikms:audit-agency-tenant-integrity', [
        '--expect-database' => DB::connection()->getDatabaseName(),
    ]))->toBe(1);
    expect(Artisan::output())->toContain('Tenant mismatches found')->toContain('access_request');
});
