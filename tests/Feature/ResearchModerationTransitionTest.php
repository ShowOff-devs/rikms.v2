<?php

use App\Exceptions\ResearchModerationTransitionException;
use App\Models\Agency;
use App\Models\ArchiveRecord;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\Research;
use App\Models\ResearchApproval;
use App\Models\ResearchFile;
use App\Models\User;
use App\Services\ResearchModerationTransitionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function transitionTestAgency(string $slug): Agency
{
    return Agency::create([
        'slug' => $slug,
        'name' => str($slug)->headline()->toString(),
        'short_name' => str($slug)->upper()->toString(),
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

function transitionTestUser(string $role, ?Agency $agency = null): User
{
    $user = User::factory()->create([
        'agency_id' => $agency?->id,
        'role' => $role,
        'status' => 'active',
    ]);

    if ($role === 'super_admin') {
        $user->forceFill([
            'two_factor_secret' => encrypt('transition-test-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['transition-recovery-code'])),
            'two_factor_confirmed_at' => now(),
        ])->save();
    }

    return $user;
}

function transitionTestResearch(Agency $agency, User $uploader, string $status): Research
{
    return Research::create([
        'slug' => 'transition-'.$status.'-'.str()->random(8),
        'agency_id' => $agency->id,
        'uploaded_by' => $uploader->id,
        'title' => str($status)->headline()->append(' Transition Research')->toString(),
        'abstract' => 'Moderation transition regression record.',
        'authors' => ['Transition Tester'],
        'publication_year' => 2026,
        'category' => 'Public Governance',
        'sdgs' => ['SDG 16'],
        'keywords' => ['moderation'],
        'status' => $status,
        'access_level' => 'public',
        'submitted_at' => in_array($status, ['submitted', 'under_review', 'approved', 'published'], true) ? now() : null,
        'approved_at' => in_array($status, ['approved', 'published'], true) ? now() : null,
        'published_at' => $status === 'published' ? now() : null,
    ]);
}

function transitionServiceRequest(User $user, array $input = []): Request
{
    $request = Request::create('/moderation-test', 'POST', $input);
    $request->setUserResolver(fn (): User => $user);

    return $request;
}

test('duplicate review includes matches outside the newest 200 records and can page past the first 20 pairs', function () {
    $agency = transitionTestAgency('duplicate-coverage');
    $uploader = transitionTestUser('agency_admin', $agency);
    $original = transitionTestResearch($agency, $uploader, 'published');
    $original->forceFill(['created_at' => now()->subYear()])->save();

    for ($index = 0; $index < 200; $index++) {
        transitionTestResearch($agency, $uploader, 'published')
            ->update(['title' => 'Record '.hash('sha256', (string) $index)]);
    }

    for ($index = 0; $index < 7; $index++) {
        transitionTestResearch($agency, $uploader, 'submitted')->update(['title' => $original->title]);
    }

    $this->actingAs(transitionTestUser('super_admin'))
        ->getJson('/api/admin/research-moderation/duplicates?page=1')
        ->assertOk()
        ->assertJsonPath('data.0.original_research_id', $original->id)
        ->assertJsonPath('meta.pagination.total', 28)
        ->assertJsonCount(20, 'data');

    $this->getJson('/api/admin/research-moderation/duplicates?page=2')
        ->assertOk()
        ->assertJsonPath('meta.pagination.current_page', 2)
        ->assertJsonCount(8, 'data');

    $matching = Research::query()->where('status', 'submitted')->firstOrFail();
    $this->getJson("/api/admin/research/{$matching->id}/moderation-duplicates")
        ->assertOk()
        ->assertJsonPath('data.0.original_research_id', $original->id)
        ->assertJsonPath('data.0.matching_research_id', $matching->id)
        ->assertJsonPath('data.0.signals.titlePoints', 90)
        ->assertJsonPath('data.0.signals.exactTitle', true)
        ->assertJsonPath('data.0.signals.sameYear', true)
        ->assertJsonPath('data.0.signals.sharedAuthorKeys', ['transition tester'])
        ->assertJsonPath('meta.pagination.total', 7)
        ->assertJsonCount(5, 'data');

    $this->getJson("/api/admin/research/{$matching->id}/moderation-duplicates?page=2")
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->postJson('/api/admin/research-moderation/duplicates/dismiss', [
        'original_research_id' => $original->id,
        'matching_research_id' => $matching->id,
    ])->assertOk();
    $this->getJson("/api/admin/research/{$matching->id}/moderation-duplicates")
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 6);
});

test('moderation evidence exposes the current main PDF, version lineage and review history within admin scope', function () {
    Storage::fake('local');
    Storage::disk('local')->put('moderation/main.pdf', '%PDF-1.4');

    $agency = transitionTestAgency('moderation-evidence');
    $uploader = transitionTestUser('agency_admin', $agency);
    $reviewer = transitionTestUser('super_admin');
    $root = transitionTestResearch($agency, $uploader, 'published');
    $parent = transitionTestResearch($agency, $uploader, 'published');
    $parent->update(['revision_parent_id' => $root->id, 'revision_number' => 2]);
    $root->update(['status' => 'superseded', 'superseded_by_id' => $parent->id]);
    $record = transitionTestResearch($agency, $uploader, 'submitted');
    $record->update(['revision_parent_id' => $parent->id, 'revision_number' => 3, 'document_type' => 'research-study']);
    $branch = transitionTestResearch($agency, $uploader, 'archived');
    $branch->update(['revision_parent_id' => $root->id, 'revision_number' => 2, 'archived_at' => now()]);
    $otherAgency = transitionTestAgency('other-moderation-evidence');
    $unrelated = transitionTestResearch($otherAgency, transitionTestUser('agency_admin', $otherAgency), 'archived');
    $unrelated->update(['revision_parent_id' => $root->id, 'revision_number' => 2]);
    $document = ResearchFile::create([
        'research_id' => $record->id,
        'agency_id' => $agency->id,
        'uploaded_by' => $uploader->id,
        'original_name' => 'main.pdf',
        'stored_name' => 'main.pdf',
        'disk' => 'local',
        'path' => 'moderation/main.pdf',
        'mime_type' => 'application/pdf',
        'extension' => 'pdf',
        'size_bytes' => 8,
        'file_type' => 'research_document',
        'status' => 'active',
        'uploaded_at' => now(),
    ]);
    $historicalDocument = $document->replicate()->fill(['research_id' => $root->id]);
    $historicalDocument->save();
    $record->approvals()->create([
        'reviewed_by' => $reviewer->id,
        'status' => 'rejected',
        'remarks' => 'Add the study methodology.',
        'reviewed_at' => now(),
    ]);

    $url = '/api/admin/research/'.$record->id;
    $browserDocumentUrl = route('admin.research.moderation-document', [$record, $document->id], absolute: false);
    $this->get($browserDocumentUrl)->assertRedirect(route('admin.login'));

    // A new tab opened with rel=noreferrer sends the session cookie without
    // the Origin or Referer Sanctum needs to recognize a stateful API request.
    $this->withSession([auth()->guard('web')->getName() => $reviewer->id]);
    session()->save();
    $this->withCookie(config('session.cookie'), session()->getId());
    session()->flush();
    auth()->forgetGuards();
    $this->get($url.'/moderation-document/'.$document->id)->assertUnauthorized();
    auth()->forgetGuards();
    $this->get($browserDocumentUrl)
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'inline; filename=main.pdf')
        ->assertStreamedContent('%PDF-1.4');
    $historicalUrl = route('admin.research.version-document', [$root], absolute: false);
    $this->get($historicalUrl)->assertOk()->assertStreamedContent('%PDF-1.4');

    $this->actingAs($reviewer)->getJson($url.'/moderation-evidence')
        ->assertOk()
        ->assertJsonPath('data.document.id', $document->id)
        ->assertJsonPath('data.document.uploader', $uploader->name)
        ->assertJsonPath('data.metadata.title', $record->title)
        ->assertJsonPath('data.metadata.revision_number', 3)
        ->assertJsonPath('data.version_timeline.agency', $agency->name)
        ->assertJsonPath('data.version_timeline.incomplete', false)
        ->assertJsonPath('data.version_timeline.versions.0.superseded_by_id', $parent->id)
        ->assertJsonPath('data.version_timeline.versions.3.parent_id', $parent->id)
        ->assertJsonPath('data.version_timeline.versions.2.events.1.label', 'Archived')
        ->assertJsonPath('data.version_timeline.versions.0.events.0.actor', $uploader->name)
        ->assertJsonFragment(['label' => 'Superseded', 'at' => $parent->published_at->toISOString()])
        ->assertJsonCount(4, 'data.version_timeline.versions')
        ->assertJsonPath('data.decisions.0.remarks', 'Add the study methodology.');
    $this->get($url.'/moderation-document/'.$document->id)
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertStreamedContent('%PDF-1.4');
    $this->get($url.'/moderation-document/'.($document->id + 1))->assertNotFound();
    $this->actingAs($uploader)->getJson($url.'/moderation-evidence')->assertForbidden();
    $this->getJson($url.'/moderation-document/'.$document->id)->assertForbidden();
    $this->get($browserDocumentUrl)->assertForbidden();
    $this->get($historicalUrl)->assertForbidden();
});

test('review history shows decisions across versions without duplicating linked approvals', function () {
    $agency = transitionTestAgency('moderation-history');
    $uploader = transitionTestUser('agency_admin', $agency);
    $reviewer = transitionTestUser('super_admin');
    $original = transitionTestResearch($agency, $uploader, 'submitted');

    $this->actingAs($reviewer)
        ->postJson("/api/admin/research/{$original->id}/approve-and-publish", [...testModerationReview($original), 'notes' => 'Verified the original main document.'])
        ->assertOk();
    $this->travel(1)->minutes();
    $revision = transitionTestResearch($agency, $uploader, 'submitted');
    $revision->update(['revision_parent_id' => $original->id, 'revision_number' => 2]);

    $this->postJson("/api/admin/research/{$revision->id}/reject", [
        'notes' => 'Provide the revised authorship and contribution statement.',
        'issue_type' => 'authorship_attribution_concern',
    ])->assertOk();
    $this->travel(1)->minutes();
    $this->postJson("/api/admin/research/{$revision->id}/archive", [
        'reason' => 'The agency withdrew the submitted revision.',
    ])->assertOk();

    $this->getJson("/api/admin/research/{$revision->id}/moderation-evidence")
        ->assertOk()
        ->assertJsonCount(3, 'data.decisions')
        ->assertJsonPath('data.decisions.0.action', 'Archived')
        ->assertJsonPath('data.decisions.0.remarks', 'The agency withdrew the submitted revision.')
        ->assertJsonPath('data.decisions.1.research_id', $revision->id)
        ->assertJsonPath('data.decisions.1.action', 'Revision requested')
        ->assertJsonPath('data.decisions.1.reviewer', $reviewer->name)
        ->assertJsonPath('data.decisions.1.issue_type', 'authorship_attribution_concern')
        ->assertJsonPath('data.decisions.1.from_status', 'submitted')
        ->assertJsonPath('data.decisions.1.to_status', 'rejected')
        ->assertJsonPath('data.decisions.2.research_id', $original->id)
        ->assertJsonPath('data.decisions.2.action', 'Approved and published');
});

test('publication requires the full current PDF review evidence', function () {
    $agency = transitionTestAgency('verified-moderation-pdf');
    $uploader = transitionTestUser('agency_admin', $agency);
    $admin = transitionTestUser('super_admin');
    $research = transitionTestResearch($agency, $uploader, 'submitted');
    $url = "/api/admin/research/{$research->id}/approve-and-publish";

    $this->actingAs($admin)->postJson($url)->assertUnprocessable();
    $review = testModerationReview($research);
    $this->postJson($url)->assertUnprocessable();
    $this->postJson($url, [...$review, 'reviewed_pdf_checksum' => str_repeat('f', 64)])
        ->assertConflict();
    expect($research->fresh()->status)->toBe('submitted');

    $this->postJson($url, $review)->assertOk()->assertJsonPath('data.status', 'published');
    $audit = AuditLog::query()->where('event', 'research.approved_published')->sole();
    expect($audit->metadata['reviewed_pdf_id'])->toBe($review['reviewed_pdf_id'])
        ->and($audit->metadata['reviewed_pdf_checksum'])->toBe($review['reviewed_pdf_checksum']);
});

test('publication continues with its audit when publication alerts are disabled', function () {
    $agency = transitionTestAgency('publication-alert-disabled');
    $research = transitionTestResearch($agency, transitionTestUser('agency_admin', $agency), 'submitted');
    $admin = transitionTestUser('super_admin');

    $this->actingAs($admin)->postJson('/api/admin/platform-settings/bulk-update', [
        'settings' => ['notifications.research_published' => false],
    ])->assertOk();
    $this->postJson("/api/admin/research/{$research->id}/approve-and-publish", testModerationReview($research))
        ->assertOk()
        ->assertJsonPath('data.status', 'published');

    expect(AuditLog::where('event', 'research.approved_published')->exists())->toBeTrue()
        ->and(Notification::where('type', 'research.approved_published')->exists())->toBeFalse();
});

test('Unicode duplicate investigations protect internal notes and block publication until cleared', function () {
    $agency = transitionTestAgency('unicode-duplicate-matching');
    $otherAgency = transitionTestAgency('unicode-duplicate-original');
    $uploader = transitionTestUser('agency_admin', $agency);
    $otherUploader = transitionTestUser('agency_admin', $otherAgency);
    $admin = transitionTestUser('super_admin');
    $original = transitionTestResearch($otherAgency, $otherUploader, 'published');
    $matching = transitionTestResearch($agency, $uploader, 'submitted');
    $original->update(['title' => '区域农业研究', 'authors' => ['王小明'], 'access_level' => 'restricted']);
    $matching->update(['title' => '区域农业研究！', 'authors' => ['王小明']]);
    $review = testModerationReview($matching);

    $this->actingAs($admin)->getJson("/api/admin/research/{$matching->id}/moderation-duplicates")
        ->assertOk()->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.signals.exactTitle', true)
        ->assertJsonPath('data.0.signals.sharedAuthorKeys', ['王小明']);
    $this->postJson('/api/admin/research-moderation/duplicates/flag', [
        'original_research_id' => $original->id,
        'matching_research_id' => $matching->id,
        'notes' => 'Confidential duplicate evidence for internal use.',
    ])->assertOk();
    $flag = AuditLog::query()->where('event', 'research.duplicate.flagged')->sole();

    $this->getJson('/api/admin/research-moderation/duplicate-investigations')
        ->assertOk()->assertJsonPath('data.0.id', $flag->id)
        ->assertJsonPath('data.0.notes', 'Confidential duplicate evidence for internal use.');
    $publish = "/api/admin/research/{$matching->id}/approve-and-publish";
    $this->postJson($publish, $review)->assertUnprocessable();

    // Also protect records written before the agency-facing note was made generic.
    $matching->approvals()->update(['remarks' => 'Private counterpart and internal rationale.']);
    $this->actingAs($uploader)->getJson("/api/agency/research/{$matching->id}")
        ->assertOk()
        ->assertJsonPath('data.moderation_note', 'This record is being reviewed for a possible duplicate.')
        ->assertDontSee('Private counterpart and internal rationale.');

    $this->actingAs($admin)
        ->postJson("/api/admin/research-moderation/duplicate-investigations/{$flag->id}/resolve", [
            'outcome' => 'not_duplicate',
            'notes' => 'The two titles refer to separate studies.',
        ])->assertOk();
    expect($matching->fresh()->latestModerationDecision)->toBeNull();
    $this->getJson('/api/admin/research-moderation/duplicate-investigations')
        ->assertOk()->assertJsonCount(0, 'data');
    $this->postJson($publish, $review)->assertOk();
});

test('published duplicate flags appear in the flagged CSV and confirmed duplicates stay blocked', function () {
    $agency = transitionTestAgency('confirmed-duplicate');
    $uploader = transitionTestUser('agency_admin', $agency);
    $admin = transitionTestUser('super_admin');
    $original = transitionTestResearch($agency, $uploader, 'published');
    $matching = transitionTestResearch($agency, $uploader, 'published');
    $matching->update(['title' => $original->title.'!']);
    $review = testModerationReview($matching);

    $this->actingAs($admin)->postJson('/api/admin/research-moderation/duplicates/flag', [
        'original_research_id' => $original->id,
        'matching_research_id' => $matching->id,
        'notes' => 'The metadata suggests a duplicate publication.',
    ])->assertOk();
    $flag = AuditLog::query()->where('event', 'research.duplicate.flagged')->sole();
    $this->getJson('/api/admin/research?moderation=1&moderation_status=flagged')
        ->assertOk()->assertJsonPath('data.0.id', $matching->id);
    $csv = $this->get('/api/admin/reports/moderation/export?moderation_status=flagged')->assertOk()->streamedContent();
    expect($csv)->toContain($matching->title)
        ->and(str_getcsv(explode("\n", $csv)[1])[0])->toBe((string) $matching->id);

    $this->postJson("/api/admin/research-moderation/duplicate-investigations/{$flag->id}/resolve", [
        'outcome' => 'confirmed_duplicate',
        'notes' => 'Source document and authorship confirmed the duplicate.',
    ])->assertOk();
    $this->postJson("/api/admin/research/{$matching->id}/archive", [
        'reason' => 'Removed the confirmed duplicate from the repository.',
    ])->assertOk();
    $this->postJson("/api/admin/research/{$matching->id}/restore")->assertUnprocessable();

    $matching->update(['status' => 'approved', 'archived_at' => null]);
    $this->postJson("/api/admin/research/{$matching->id}/publish", $review)->assertUnprocessable();
});

dataset('legal research moderation transitions', [
    'submitted can be approved' => ['submitted', 'approve', 'approved', 'research.approved', []],
    'under review can be approved' => ['under_review', 'approve', 'approved', 'research.approved', []],
    'submitted can be rejected' => ['submitted', 'reject', 'rejected', 'research.rejected', ['notes' => 'Return this record for documented metadata revisions.']],
    'under review can be rejected' => ['under_review', 'reject', 'rejected', 'research.rejected', ['notes' => 'Return this record for documented metadata revisions.']],
    'submitted can be approved and published' => ['submitted', 'approve-and-publish', 'published', 'research.approved_published', []],
    'under review can be approved and published' => ['under_review', 'approve-and-publish', 'published', 'research.approved_published', []],
    'approved can be published' => ['approved', 'publish', 'published', 'research.published', []],
    'rejected can be returned' => ['rejected', 'return', 'draft', 'research.returned', []],
    'under review can be returned' => ['under_review', 'return', 'draft', 'research.returned', []],
    'approved can be archived' => ['approved', 'archive', 'archived', 'research.archived', ['reason' => 'Archived after a completed documented moderation review.']],
    'rejected can be archived' => ['rejected', 'archive', 'archived', 'research.archived', ['reason' => 'Archived after a completed documented moderation review.']],
    'published can be archived' => ['published', 'archive', 'archived', 'research.archived', ['reason' => 'Archived after a completed documented moderation review.']],
]);

test('every legal research moderation transition still commits its related side effects', function (
    string $startingStatus,
    string $endpoint,
    string $expectedStatus,
    string $auditEvent,
    array $payload,
) {
    $agency = transitionTestAgency('legal-'.$startingStatus.'-'.str()->random(5));
    $agencyAdmin = transitionTestUser('agency_admin', $agency);
    $superAdmin = transitionTestUser('super_admin');
    $research = transitionTestResearch($agency, $agencyAdmin, $startingStatus);

    if (in_array($endpoint, ['approve', 'approve-and-publish', 'publish'], true)) {
        $payload += testModerationReview($research);
    }

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/research/{$research->id}/{$endpoint}", $payload)
        ->assertOk()
        ->assertJsonPath('data.status', $expectedStatus);

    expect($research->fresh()->status)->toBe($expectedStatus)
        ->and(AuditLog::query()->where('event', $auditEvent)->where('auditable_id', $research->id)->count())->toBe(1)
        ->and(Notification::query()->where('agency_id', $agency->id)->count())->toBe(1);

    if (in_array($endpoint, ['approve', 'approve-and-publish', 'reject', 'publish', 'return'], true)) {
        expect(ResearchApproval::query()->where('research_id', $research->id)->count())->toBe(1);
    } else {
        expect(ArchiveRecord::query()->where('archivable_id', $research->id)->count())->toBe(1);
    }
})->with('legal research moderation transitions');

test('a moderation transition stores authoritative audit context and matching notification identity', function () {
    $agency = transitionTestAgency('authoritative-audit');
    $agencyAdmin = transitionTestUser('agency_admin', $agency);
    $superAdmin = transitionTestUser('super_admin');
    $research = transitionTestResearch($agency, $agencyAdmin, 'submitted');

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/research/{$research->id}/approve", [
            ...testModerationReview($research),
            'notes' => 'Approved after authoritative audit verification.',
        ])
        ->assertOk();

    $decision = ResearchApproval::query()->where('research_id', $research->id)->sole();
    $audit = AuditLog::query()->where('event', 'research.approved')->where('auditable_id', $research->id)->sole();
    $notification = Notification::query()->where('agency_id', $agency->id)->sole();

    expect(Str::isUuid($audit->transition_id))->toBeTrue()
        ->and($notification->transition_id)->toBe($audit->transition_id)
        ->and($notification->data['transition_id'])->toBe($audit->transition_id)
        ->and($audit->user_id)->toBe($superAdmin->id)
        ->and($audit->auditable_type)->toBe($research->getMorphClass())
        ->and($audit->auditable_id)->toBe($research->id)
        ->and($audit->old_values['status'])->toBe('submitted')
        ->and($audit->new_values['status'])->toBe('approved')
        ->and($audit->metadata['transition_id'])->toBe($audit->transition_id)
        ->and($audit->metadata['moderation_action'])->toBe(ResearchModerationTransitionService::APPROVE)
        ->and($audit->metadata['decision_id'])->toBe($decision->id)
        ->and($audit->metadata['notes'])->toBe('Approved after authoritative audit verification.');
});

test('archived research can be restored to its recorded previous status', function () {
    $agency = transitionTestAgency('legal-restore');
    $agencyAdmin = transitionTestUser('agency_admin', $agency);
    $superAdmin = transitionTestUser('super_admin');
    $research = transitionTestResearch($agency, $agencyAdmin, 'archived');
    $research->update([
        'archived_at' => now(),
        'archived_by' => $superAdmin->id,
        'archive_reason' => 'Archived before restoration regression coverage.',
    ]);
    $archive = ArchiveRecord::create([
        'archivable_type' => $research->getMorphClass(),
        'archivable_id' => $research->id,
        'archived_by' => $superAdmin->id,
        'reason' => 'Archived before restoration regression coverage.',
        'metadata' => ['previous_status' => 'approved'],
        'archived_at' => now(),
    ]);

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/research/{$research->id}/restore")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    expect($research->fresh()->archived_at)->toBeNull()
        ->and($archive->fresh()->restored_at)->not->toBeNull()
        ->and(AuditLog::query()->where('event', 'research.restored')->where('auditable_id', $research->id)->count())->toBe(1)
        ->and(Notification::query()->where('agency_id', $agency->id)->where('type', 'research.restored')->count())->toBe(1);
});

test('illegal and repeated moderation actions do not duplicate decisions audits or notifications', function () {
    $agency = transitionTestAgency('duplicate-transition');
    $agencyAdmin = transitionTestUser('agency_admin', $agency);
    $superAdmin = transitionTestUser('super_admin');
    $research = transitionTestResearch($agency, $agencyAdmin, 'submitted');

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/research/{$research->id}/approve", testModerationReview($research))
        ->assertOk();

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/research/{$research->id}/approve")
        ->assertUnprocessable()
        ->assertJsonPath('errors.code.0', 'RESEARCH_MODERATION_TRANSITION_INVALID')
        ->assertJsonPath('errors.current_status.0', 'approved');

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/research/{$research->id}/reject", [
            'notes' => 'This transition is no longer legally available.',
        ])
        ->assertUnprocessable();

    expect($research->fresh()->status)->toBe('approved')
        ->and(ResearchApproval::query()->where('research_id', $research->id)->count())->toBe(1)
        ->and(AuditLog::query()->where('auditable_id', $research->id)->count())->toBe(1)
        ->and(Notification::query()->where('agency_id', $agency->id)->count())->toBe(1);
});

test('a stale locked state produces a conflict and no losing side effects', function () {
    $agency = transitionTestAgency('stale-transition');
    $agencyAdmin = transitionTestUser('agency_admin', $agency);
    $superAdmin = transitionTestUser('super_admin');
    $research = transitionTestResearch($agency, $agencyAdmin, 'submitted');
    $staleResearch = $research->fresh();
    $research->update(['status' => 'rejected']);

    try {
        app(ResearchModerationTransitionService::class)->transition(
            transitionServiceRequest($superAdmin),
            $staleResearch,
            ResearchModerationTransitionService::APPROVE,
        );
        $this->fail('Expected a stale moderation conflict.');
    } catch (ResearchModerationTransitionException $exception) {
        expect($exception->stale)->toBeTrue()
            ->and($exception->statusCode())->toBe(409)
            ->and($exception->currentStatus)->toBe('rejected');
    }

    expect(ResearchApproval::query()->where('research_id', $research->id)->count())->toBe(0)
        ->and(AuditLog::query()->where('auditable_id', $research->id)->count())->toBe(0)
        ->and(Notification::query()->where('agency_id', $agency->id)->count())->toBe(0);
});

test('the moderation API exposes a frontend compatible stale conflict response', function () {
    $agency = transitionTestAgency('api-stale-transition');
    $agencyAdmin = transitionTestUser('agency_admin', $agency);
    $superAdmin = transitionTestUser('super_admin');
    $research = transitionTestResearch($agency, $agencyAdmin, 'submitted');
    $exception = new ResearchModerationTransitionException(
        'This research was changed by another moderation request. Refresh the record before trying again.',
        'rejected',
        true,
    );
    $service = Mockery::mock(ResearchModerationTransitionService::class);
    $service->shouldReceive('transition')->once()->andThrow($exception);
    $this->app->instance(ResearchModerationTransitionService::class, $service);

    $this->actingAs($superAdmin)
        ->postJson("/api/admin/research/{$research->id}/approve")
        ->assertConflict()
        ->assertJsonPath('errors.research.0', $exception->getMessage())
        ->assertJsonPath('errors.code.0', 'RESEARCH_MODERATION_CONFLICT')
        ->assertJsonPath('errors.current_status.0', 'rejected')
        ->assertJsonPath('errors.refresh_url.0', "/api/admin/research/{$research->id}");
});

test('a rolled back moderation transition commits no decision audit or success notification', function () {
    $agency = transitionTestAgency('rollback-transition');
    $agencyAdmin = transitionTestUser('agency_admin', $agency);
    $superAdmin = transitionTestUser('super_admin');
    $research = transitionTestResearch($agency, $agencyAdmin, 'submitted');
    $event = 'eloquent.created: '.ResearchApproval::class;

    Event::listen($event, function (): never {
        throw new RuntimeException('Forced failure after decision insert.');
    });

    try {
        app(ResearchModerationTransitionService::class)->transition(
            transitionServiceRequest($superAdmin, testModerationReview($research)),
            $research->fresh(),
            ResearchModerationTransitionService::APPROVE,
        );
        $this->fail('Expected the forced transition failure.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Forced failure after decision insert.');
    } finally {
        Event::forget($event);
    }

    expect($research->fresh()->status)->toBe('submitted')
        ->and(ResearchApproval::query()->where('research_id', $research->id)->count())->toBe(0)
        ->and(AuditLog::query()->where('auditable_id', $research->id)->count())->toBe(0)
        ->and(Notification::query()->where('agency_id', $agency->id)->count())->toBe(0);
});

test('a forced authoritative audit insertion failure rolls back the moderation decision', function () {
    $agency = transitionTestAgency('audit-failure-transition');
    $agencyAdmin = transitionTestUser('agency_admin', $agency);
    $superAdmin = transitionTestUser('super_admin');
    $research = transitionTestResearch($agency, $agencyAdmin, 'submitted');
    $event = 'eloquent.creating: '.AuditLog::class;

    Event::listen($event, function (): never {
        throw new RuntimeException('Forced authoritative moderation audit failure.');
    });

    try {
        app(ResearchModerationTransitionService::class)->transition(
            transitionServiceRequest($superAdmin, testModerationReview($research)),
            $research->fresh(),
            ResearchModerationTransitionService::APPROVE,
        );
        $this->fail('Expected the authoritative audit insertion failure.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Forced authoritative moderation audit failure.');
    } finally {
        Event::forget($event);
    }

    expect($research->fresh()->status)->toBe('submitted')
        ->and(ResearchApproval::query()->where('research_id', $research->id)->count())->toBe(0)
        ->and(AuditLog::query()->where('auditable_id', $research->id)->count())->toBe(0)
        ->and(Notification::query()->where('agency_id', $agency->id)->count())->toBe(0);
});

test('the moderation API does not report success when authoritative audit insertion fails', function () {
    $agency = transitionTestAgency('api-audit-failure-transition');
    $agencyAdmin = transitionTestUser('agency_admin', $agency);
    $superAdmin = transitionTestUser('super_admin');
    $research = transitionTestResearch($agency, $agencyAdmin, 'submitted');
    $event = 'eloquent.creating: '.AuditLog::class;

    Event::listen($event, function (): never {
        throw new RuntimeException('Forced API moderation audit failure.');
    });

    try {
        $this->actingAs($superAdmin)
            ->postJson("/api/admin/research/{$research->id}/approve", testModerationReview($research))
            ->assertServerError();
    } finally {
        Event::forget($event);
    }

    expect($research->fresh()->status)->toBe('submitted')
        ->and(ResearchApproval::query()->where('research_id', $research->id)->count())->toBe(0)
        ->and(AuditLog::query()->where('auditable_id', $research->id)->count())->toBe(0)
        ->and(Notification::query()->where('agency_id', $agency->id)->count())->toBe(0);
});

test('a forced notification insertion failure rolls back decision and authoritative audit', function () {
    $agency = transitionTestAgency('notification-failure-transition');
    $agencyAdmin = transitionTestUser('agency_admin', $agency);
    $superAdmin = transitionTestUser('super_admin');
    $research = transitionTestResearch($agency, $agencyAdmin, 'submitted');
    $event = 'eloquent.creating: '.Notification::class;

    Event::listen($event, function (): never {
        throw new RuntimeException('Forced moderation notification insertion failure.');
    });

    try {
        app(ResearchModerationTransitionService::class)->transition(
            transitionServiceRequest($superAdmin, testModerationReview($research)),
            $research->fresh(),
            ResearchModerationTransitionService::APPROVE,
        );
        $this->fail('Expected the moderation notification insertion failure.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Forced moderation notification insertion failure.');
    } finally {
        Event::forget($event);
    }

    expect($research->fresh()->status)->toBe('submitted')
        ->and(ResearchApproval::query()->where('research_id', $research->id)->count())->toBe(0)
        ->and(AuditLog::query()->where('auditable_id', $research->id)->count())->toBe(0)
        ->and(Notification::query()->where('agency_id', $agency->id)->count())->toBe(0);
});

test('existing moderation authorization and agency boundaries remain enforced', function () {
    $agency = transitionTestAgency('authorization-transition');
    $agencyAdmin = transitionTestUser('agency_admin', $agency);
    $otherAgency = transitionTestAgency('authorization-transition-other');
    $otherAgencyAdmin = transitionTestUser('agency_admin', $otherAgency);
    $research = transitionTestResearch($agency, $agencyAdmin, 'submitted');

    $this->actingAs($agencyAdmin)
        ->postJson("/api/admin/research/{$research->id}/approve")
        ->assertForbidden();

    $this->actingAs($otherAgencyAdmin)
        ->postJson("/api/admin/research/{$research->id}/reject", [
            'notes' => 'An unauthorized cross-agency moderation attempt.',
        ])
        ->assertForbidden();

    expect($research->fresh()->status)->toBe('submitted')
        ->and(ResearchApproval::query()->where('research_id', $research->id)->count())->toBe(0)
        ->and(AuditLog::query()->where('auditable_id', $research->id)->count())->toBe(0)
        ->and(Notification::query()->where('agency_id', $agency->id)->count())->toBe(0);
});
