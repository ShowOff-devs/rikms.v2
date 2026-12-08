<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\AuthoritativeMainPdfException;
use App\Exceptions\DraftWriteConflictException;
use App\Exceptions\MalwareScanException;
use App\Exceptions\UploadConstraintException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Agency\DeleteResearchFileRequest;
use App\Http\Requests\Agency\ReplacePARMainPdfRequest;
use App\Http\Requests\Agency\StoreAgencyResearchRequest;
use App\Http\Requests\Agency\StoreReportHighlightFileRequest;
use App\Http\Requests\Agency\StoreResearchFileRequest;
use App\Http\Requests\Agency\SubmitAgencyResearchRequest;
use App\Http\Requests\Agency\UpdateAgencyResearchRequest;
use App\Http\Resources\ResearchFileResource;
use App\Http\Resources\ResearchResource;
use App\Models\Agency;
use App\Models\ArchiveRecord;
use App\Models\Notification;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\ResearchReportHighlight;
use App\Services\AiPipelineDispatcher;
use App\Services\AiPipelineResultWriter;
use App\Services\AiPipelineRunManager;
use App\Services\AuthoritativeMainPdfSelector;
use App\Services\PlatformSettingsService;
use App\Services\QuarantinedUploadStorage;
use App\Services\Reports\DocumentTypeResolver;
use App\Services\Reports\PARAiMetadataAvailability;
use App\Services\Reports\PARDraftService;
use App\Services\Reports\ReportDraftServiceDispatcher;
use App\Services\Reports\ReportSubmissionValidator;
use App\Services\Reports\ResearchFileTypePolicy;
use App\Services\RequiredAuditWriter;
use App\Services\ResearchFileStorage;
use App\Services\ResearchUploadCommitService;
use App\Services\UploadQuotaService;
use App\Services\UploadSecurityScanner;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\DocumentTypes;
use App\Support\PublicMetadata;
use App\Support\ResearchSlugger;
use App\Support\SecurityEventLogger;
use App\Support\Statuses;
use App\Support\UserNotificationPreferences;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AgencyResearchWriteController extends Controller
{
    private const PAR_METADATA_FIELDS = [
        'title', 'abstract', 'authors', 'publication_year', 'category',
        'sdgs', 'keywords', 'public_metadata', 'public_metadata_fields',
    ];

    public function __construct(
        private readonly PlatformSettingsService $settings,
        private readonly AiPipelineDispatcher $aiPipelineDispatcher,
        private readonly UploadSecurityScanner $uploadSecurityScanner,
        private readonly QuarantinedUploadStorage $quarantinedUploadStorage,
        private readonly ResearchFileStorage $researchFileStorage,
        private readonly ResearchUploadCommitService $researchUploadCommitter,
        private readonly UploadQuotaService $uploadQuota,
        private readonly ReportDraftServiceDispatcher $reportDraftServices,
        private readonly ReportSubmissionValidator $reportSubmissionValidator,
        private readonly DocumentTypeResolver $documentTypeResolver,
        private readonly ResearchFileTypePolicy $fileTypePolicy,
        private readonly RequiredAuditWriter $requiredAuditWriter,
        private readonly AuthoritativeMainPdfSelector $mainPdfSelector,
        private readonly PARDraftService $parDrafts,
    ) {}

    public function store(StoreAgencyResearchRequest $request): JsonResponse
    {
        return $this->storeForDocumentType($request, DocumentTypes::RESEARCH_STUDY);
    }

    public function storeTerminalReport(StoreAgencyResearchRequest $request): JsonResponse
    {
        return $this->storeForDocumentType($request, DocumentTypes::TERMINAL_REPORT);
    }

    public function storeProjectAccomplishment(StoreAgencyResearchRequest $request): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        if ($key !== null && ! Str::isUuid($key)) {
            throw ValidationException::withMessages(['idempotency_key' => ['The draft retry key must be a UUID.']]);
        }

        return $this->storeForDocumentType($request, DocumentTypes::PROJECT_ACCOMPLISHMENT, $key);
    }

    private function storeForDocumentType(StoreAgencyResearchRequest $request, string $documentType, ?string $creationKey = null): JsonResponse
    {
        $user = $request->user();

        if ($documentType === DocumentTypes::RESEARCH_STUDY
            && $this->categoryLooksLikeReport($request->validated('category'))) {
            throw ValidationException::withMessages([
                'document_type' => ['Create PAR and Terminal Report drafts through their document-specific workflow.'],
            ]);
        }
        $this->assertSupplementaryMetadataScope($request->validated(), $documentType === DocumentTypes::PROJECT_ACCOMPLISHMENT);

        $keyHash = $creationKey === null ? null : hash('sha256', "{$user->agency_id}:{$user->id}:".strtolower($creationKey));
        [$research, $replayed] = DB::transaction(function () use ($request, $user, $documentType, $keyHash): array {
            if ($keyHash !== null) {
                // Serialize this user's keyed creates through the existing user row.
                $lockedActor = $user->newQuery()->whereKey($user->id)->lockForUpdate()->first();
                if (! $lockedActor || (int) $lockedActor->agency_id !== (int) $user->agency_id
                    || ! $lockedActor->can('createAgencyDraft', Research::class)) {
                    throw new AuthorizationException;
                }

                $existing = Research::withTrashed()
                    ->where('agency_id', $user->agency_id)->where('uploaded_by', $user->id)
                    ->where('document_type', $documentType)->where('par_creation_key_hash', $keyHash)
                    ->first();
                if ($existing) {
                    abort_if($existing->trashed() || $existing->archived_at !== null, 409, 'The original PAR draft is no longer available.');

                    return [$existing, true];
                }
            }

            $validated = $request->validated();
            $validated['research_owner_name'] = trim((string) ($validated['research_owner_name'] ?? '')) ?: $user->name;
            $validated['research_owner_email'] = mb_strtolower(trim((string) ($validated['research_owner_email'] ?? ''))) ?: $user->email;
            $validated['notify_owner_access_requests'] ??= true;
            $validated['notify_owner_research_inquiries'] ??= false;
            $validated['send_owner_copy_to_admin'] ??= false;
            $research = Research::create(array_merge(
                $this->researchPayload($validated),
                [
                    'slug' => ResearchSlugger::generateUniqueResearchSlug($request->string('title')->toString()),
                    'agency_id' => $user->agency_id,
                    'uploaded_by' => $user->id,
                    'document_type' => $documentType,
                    'status' => Statuses::RESEARCH_DRAFT,
                    'access_level' => $request->validated('access_level', 'request_required'),
                ],
            ));

            if ($keyHash !== null) {
                $research->forceFill(['par_creation_key_hash' => $keyHash])->save();
            }

            $this->reportDraftServices->persist($research, $validated, (int) $user->id);

            AuditLogger::record($request, 'research.created', $research, null, $research->only([
                'id',
                'agency_id',
                'uploaded_by',
                'title',
                'status',
                'access_level',
            ]));

            $this->notifyAgencyResearchCreated($research);

            return [$research, false];
        });

        return ApiResponse::success(
            $replayed ? 'Existing PAR draft recovered.' : 'Agency research draft created.',
            (new ResearchResource($this->loadResearchResponseRelations($research)))->resolve($request),
            $creationKey === null ? [] : ['idempotency_replayed' => $replayed],
            $replayed ? 200 : 201,
        );
    }

    private function categoryLooksLikeReport(mixed $category): bool
    {
        $normalized = mb_strtolower((string) $category);

        return str_contains($normalized, 'terminal report')
            || str_contains($normalized, 'project accomplishment');
    }

    public function update(UpdateAgencyResearchRequest $request, Research $research): JsonResponse
    {
        $expectedDraftVersion = $request->validated('expected_draft_version');
        $expectedUpdatedAt = $request->validated('expected_updated_at');
        $actor = $request->user();

        try {
            $confirmed = DB::transaction(function () use ($request, $research, $actor, $expectedDraftVersion, $expectedUpdatedAt): ?Research {
                $lockedResearch = Research::query()
                    ->whereKey($research->id)
                    ->where('agency_id', $actor?->agency_id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedResearch || ! $actor?->isActive() || ! $actor->can('updateAgencyDraft', $lockedResearch)) {
                    throw new AuthorizationException;
                }

                $lockedDetail = $lockedResearch->reportDetail()->lockForUpdate()->first();

                if ($lockedDetail) {
                    $lockedResearch->setRelation('reportDetail', $lockedDetail);
                }

                $currentDraftVersion = (int) ($lockedDetail?->draft_version ?? 0);

                if ($expectedDraftVersion !== null && (int) $expectedDraftVersion !== $currentDraftVersion) {
                    throw new DraftWriteConflictException('expected_draft_version');
                }

                if ($expectedDraftVersion === null && $expectedUpdatedAt
                    && $lockedResearch->updated_at?->toISOString() !== $expectedUpdatedAt) {
                    throw new DraftWriteConflictException('expected_updated_at');
                }

                $oldValues = $lockedResearch->only([
                    'title',
                    'abstract',
                    'authors',
                    'publication_year',
                    'category',
                    'sdgs',
                    'keywords',
                    'public_metadata',
                    'public_metadata_fields',
                    'access_level',
                    'embargo_until',
                    'external_url',
                    'research_owner_name',
                    'research_owner_email',
                    'notify_owner_access_requests',
                    'notify_owner_research_inquiries',
                    'send_owner_copy_to_admin',
                ]);
                $validated = $request->validated();
                $payload = $this->researchPayload($validated);
                $isPAR = $this->documentTypeResolver->resolve($lockedResearch) === DocumentTypes::PROJECT_ACCOMPLISHMENT;
                $manualReason = $validated['par_manual_metadata_reason'] ?? null;
                if ($manualReason !== null && ! $isPAR) {
                    throw ValidationException::withMessages(['par_manual_metadata_reason' => ['Manual fallback is only available for PARs.']]);
                }
                $this->assertSupplementaryMetadataScope($validated, $isPAR);
                $supplementaryChanged = false;
                if (array_key_exists('par_supplementary_metadata', $payload)) {
                    $previous = $lockedResearch->par_supplementary_metadata ?? [];
                    $next = array_replace($previous, $payload['par_supplementary_metadata']);
                    ksort($next);
                    ksort($previous);
                    $supplementaryChanged = $next !== $previous;
                    if ($supplementaryChanged) {
                        $payload['par_supplementary_metadata'] = $next;
                    } else {
                        unset($payload['par_supplementary_metadata']);
                    }
                }

                if ($isPAR && array_key_exists('public_metadata', $validated) && ! array_key_exists('public_metadata_fields', $validated)) {
                    // Updating metadata text never grants new public visibility.
                    unset($payload['public_metadata_fields']);
                    $existingFields = $lockedResearch->public_metadata_fields;
                    $fields = $existingFields === null
                        ? PublicMetadata::fieldListFromMetadata($lockedResearch->public_metadata)
                        : PublicMetadata::normalizeFieldList($existingFields);
                    $payload['public_metadata'] = array_values(array_filter(
                        $payload['public_metadata'],
                        fn (array $entry): bool => in_array($entry['key'], $fields, true),
                    ));
                }

                if ($isPAR && ($payload['public_metadata_fields'] ?? null) === []) {
                    $payload['public_metadata'] = [];
                }

                if (! $lockedResearch->slug && ! empty($payload['title'])) {
                    $payload['slug'] = ResearchSlugger::generateUniqueResearchSlug((string) $payload['title'], (int) $lockedResearch->id);
                }

                $lockedResearch->fill($payload);
                $reportSections = array_diff_key($validated, array_flip([
                    ...array_keys($oldValues), 'sdg_tags', 'par_supplementary_metadata', 'expected_draft_version',
                    'expected_updated_at', 'expected_ai_file_id', 'expected_ai_file_checksum',
                    'par_manual_metadata_reason', 'par_manual_metadata_verified',
                ]));
                if ($isPAR && ($payload !== [] || $reportSections !== [] || $manualReason !== null || array_key_exists('par_supplementary_metadata', $validated)) && $expectedDraftVersion === null) {
                    throw ValidationException::withMessages([
                        'expected_draft_version' => ['Reload this PAR before saving draft changes.'],
                    ]);
                }

                $expectedAiFile = $validated['expected_ai_file_id'] ?? null;
                $mainPdf = null;
                if ($isPAR && ($lockedResearch->isDirty(self::PAR_METADATA_FIELDS) || $expectedAiFile !== null)) {
                    try {
                        $mainPdf = $this->mainPdfSelector->select($lockedResearch, (int) $actor->agency_id, true);
                        if ($expectedAiFile !== null && ((int) $mainPdf->id !== (int) $expectedAiFile
                            || ! hash_equals(strtolower((string) $mainPdf->checksum), strtolower($validated['expected_ai_file_checksum'])))) {
                            throw new DraftWriteConflictException('expected_ai_file_id');
                        }
                    } catch (AuthoritativeMainPdfException $exception) {
                        // Ordinary metadata edits are also available before the first PDF upload.
                        if ($expectedAiFile !== null || $exception->reason !== 'MAIN_PDF_NOT_FOUND') {
                            throw new DraftWriteConflictException('expected_ai_file_id');
                        }
                    }
                }

                if ($isPAR) {
                    $fallback = app(PARAiMetadataAvailability::class);
                    $manualState = null;
                    if ($manualReason !== null && ! $fallback->manualFallbackConfirmed($mainPdf)) {
                        $manualState = $fallback->manualFallbackState($mainPdf, app(AiPipelineRunManager::class)->run($mainPdf));
                        if ($manualState === null) {
                            throw ValidationException::withMessages(['par_manual_metadata_reason' => ['Manual continuation is no longer available. Check the current AI status.']]);
                        }
                        $mainPdf->update(['metadata' => array_replace($mainPdf->metadata ?? [], [
                            'par_manual_metadata_file_id' => $mainPdf->id,
                            'par_manual_metadata_checksum' => $mainPdf->checksum,
                        ])]);
                    }
                    $before = $reportSections === [] ? [] : $this->parDrafts->snapshot($lockedResearch);
                    $parentChanged = $lockedResearch->isDirty();
                    if ($parentChanged) {
                        $lockedResearch->save();
                    }
                    if ($parentChanged || $reportSections !== []) {
                        $this->parDrafts->persistWithoutVersion($lockedResearch->refresh(), $validated, (int) $actor->id);
                    }
                    $after = $reportSections === [] ? [] : $this->parDrafts->snapshot($lockedResearch);
                    $changedSections = array_keys(array_filter($after, fn ($value, $key) => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH));
                    if ($supplementaryChanged) {
                        $changedSections[] = 'par_supplementary_metadata';
                    }
                    if (! $parentChanged && $changedSections === [] && $manualState === null) {
                        return $this->loadResearchResponseRelations($lockedResearch->refresh());
                    }

                    $savedVersion = $currentDraftVersion + 1;
                    $lockedResearch->reportDetail()->updateOrCreate([], ['draft_version' => $savedVersion]);
                    $lockedResearch->touch();

                    if ($manualState !== null) {
                        $this->requiredAuditWriter->record($request, 'par.manual_metadata_confirmed', $lockedResearch, metadata: [
                            'reason' => $manualReason,
                            'ai_availability' => $manualState,
                            'file_id' => $mainPdf->id,
                            'file_checksum' => $mainPdf->checksum,
                            'draft_version' => $savedVersion,
                        ]);
                    }

                    $this->requiredAuditWriter->record(
                        $request,
                        'research.updated',
                        $lockedResearch,
                        $oldValues,
                        $lockedResearch->fresh()->only(array_keys($oldValues)),
                        ['previous_draft_version' => $currentDraftVersion, 'draft_version' => $savedVersion, 'changed_sections' => $changedSections],
                    );

                    return $this->loadResearchResponseRelations($lockedResearch->refresh());
                }

                $lockedResearch->save();
                $this->reportDraftServices->persist($lockedResearch->refresh(), $validated, (int) $actor->id);

                AuditLogger::record(
                    $request,
                    'research.updated',
                    $lockedResearch,
                    $oldValues,
                    $lockedResearch->fresh()->only(array_keys($oldValues)),
                );

                return null;
            });
        } catch (DraftWriteConflictException $exception) {
            return ApiResponse::error(
                $exception->getMessage(),
                [$exception->field => ['The draft has changed since it was loaded.']],
                409,
            );
        }

        return ApiResponse::success(
            'Agency research draft updated.',
            (new ResearchResource($confirmed ?? $this->loadResearchResponseRelations($research->refresh())))->resolve($request),
        );
    }

    public function submit(SubmitAgencyResearchRequest $request, Research $research): JsonResponse
    {
        $actor = $request->user();
        $expectedDraftVersion = $request->validated('expected_draft_version');
        $expectedUpdatedAt = $request->validated('expected_updated_at');

        try {
            $research = DB::transaction(function () use ($request, $research, $actor, $expectedDraftVersion, $expectedUpdatedAt): Research {
                $lockedResearch = Research::query()
                    ->whereKey($research->id)
                    ->where('agency_id', $actor?->agency_id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedResearch || ! $actor?->isActive() || ! $actor->can('submit', $lockedResearch)) {
                    throw new AuthorizationException;
                }

                $lockedDetail = $lockedResearch->reportDetail()->lockForUpdate()->first();

                if ($lockedDetail) {
                    $lockedResearch->setRelation('reportDetail', $lockedDetail);
                    $currentDraftVersion = (int) $lockedDetail->draft_version;

                    if ($expectedDraftVersion === null || (int) $expectedDraftVersion !== $currentDraftVersion) {
                        throw new DraftWriteConflictException('expected_draft_version');
                    }
                } elseif ($expectedUpdatedAt !== null
                    && $lockedResearch->updated_at?->toISOString() !== $expectedUpdatedAt) {
                    throw new DraftWriteConflictException('expected_updated_at');
                }

                $this->reportSubmissionValidator->validate($lockedResearch);
                $oldValues = $lockedResearch->only(['status', 'submitted_at']);
                $lockedResearch->update([
                    'status' => Statuses::RESEARCH_SUBMITTED,
                    'submitted_at' => now(),
                ]);

                $this->requiredAuditWriter->record(
                    $request,
                    'research.submitted',
                    $lockedResearch,
                    $oldValues,
                    $lockedResearch->fresh()->only(['status', 'submitted_at']),
                    ['notes' => $request->validated('notes')],
                );

                return $lockedResearch;
            });
        } catch (DraftWriteConflictException $exception) {
            return ApiResponse::error(
                $exception->getMessage(),
                [$exception->field => ['The draft has changed since it was loaded.']],
                409,
            );
        }

        return ApiResponse::success(
            'Agency research submitted for moderation.',
            (new ResearchResource($this->loadResearchResponseRelations($research->refresh())))->resolve($request),
        );
    }

    public function createRevision(Request $request, Research $research): JsonResponse
    {
        if (! $request->user()?->can('createRevision', $research)) {
            return ApiResponse::error('Only published research from your agency can be revised.', [], 403);
        }

        $copiedObjects = [];

        try {
            $result = DB::transaction(function () use ($request, $research, &$copiedObjects): array {
                $actor = $request->user();

                if (! $actor?->isActive() || $actor->agency_id === null) {
                    throw new AuthorizationException;
                }

                Agency::query()->whereKey($actor->agency_id)->lockForUpdate()->firstOrFail();
                $lockedResearch = Research::query()
                    ->whereKey($research->id)
                    ->where('agency_id', $actor->agency_id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedResearch || ! $actor->can('createRevision', $lockedResearch)) {
                    throw new AuthorizationException;
                }

                $existingRevision = Research::query()
                    ->where('active_revision_parent_id', $lockedResearch->id)
                    ->latest()
                    ->first();

                if ($existingRevision) {
                    return ['revision' => $existingRevision, 'created' => false];
                }

                $lockedResearch->load([
                    'reportHighlights.files' => fn ($query) => $query
                        ->where('status', 'active')
                        ->whereNull('archived_at'),
                ]);
                $revisionBytes = $lockedResearch->reportHighlights
                    ->flatMap->files
                    ->sum(fn (ResearchFile $file): int => max(0, (int) $file->size_bytes));

                if (! $this->uploadQuota->canStore((int) $lockedResearch->agency_id, $revisionBytes)) {
                    throw new UploadConstraintException($this->uploadQuota->message());
                }

                $revision = Research::create([
                    'slug' => ResearchSlugger::generateUniqueResearchSlug($lockedResearch->title.' revision '.((int) $lockedResearch->revision_number + 1)),
                    'agency_id' => $lockedResearch->agency_id,
                    'uploaded_by' => $actor->id,
                    'revision_parent_id' => $lockedResearch->id,
                    'revision_number' => (int) $lockedResearch->revision_number + 1,
                    'title' => $lockedResearch->title,
                    'abstract' => $lockedResearch->abstract,
                    'authors' => $lockedResearch->authors ?? [],
                    'publication_year' => $lockedResearch->publication_year,
                    'category' => $lockedResearch->category,
                    'document_type' => $lockedResearch->document_type,
                    'sdgs' => $lockedResearch->sdgs ?? [],
                    'keywords' => $lockedResearch->keywords ?? [],
                    'public_metadata' => $lockedResearch->public_metadata ?? [],
                    'public_metadata_fields' => $lockedResearch->public_metadata_fields ?? [],
                    ...($lockedResearch->par_supplementary_metadata !== null
                        ? ['par_supplementary_metadata' => $lockedResearch->par_supplementary_metadata] : []),
                    'status' => Statuses::RESEARCH_DRAFT,
                    'access_level' => $lockedResearch->access_level,
                    'downloads' => 0,
                    'embargo_until' => $lockedResearch->embargo_until,
                    'external_url' => $lockedResearch->external_url,
                    'research_owner_name' => $lockedResearch->research_owner_name,
                    'research_owner_email' => $lockedResearch->research_owner_email,
                    'notify_owner_access_requests' => $lockedResearch->notify_owner_access_requests,
                    'notify_owner_research_inquiries' => $lockedResearch->notify_owner_research_inquiries,
                    'send_owner_copy_to_admin' => $lockedResearch->send_owner_copy_to_admin,
                ]);

                if ($lockedResearch->project_report_series_id !== null) {
                    $revision->forceFill([
                        'project_report_series_id' => $lockedResearch->project_report_series_id,
                    ])->save();
                }

                $this->copyReportDataToRevision($lockedResearch, $revision, $copiedObjects);

                AuditLogger::record($request, 'research.revision_created', $revision, null, [
                    'source_research_id' => $lockedResearch->id,
                    'revision_number' => $revision->revision_number,
                    'status' => $revision->status,
                ]);

                return ['revision' => $revision, 'created' => true];
            });
        } catch (UploadConstraintException $exception) {
            $this->researchFileStorage->cleanup($copiedObjects);

            return ApiResponse::error($exception->getMessage(), [], $exception->statusCode);
        } catch (QueryException $exception) {
            $this->researchFileStorage->cleanup($copiedObjects);

            if ($this->isConstraintViolation($exception, 'research_active_revision_parent_unique')) {
                $existingRevision = Research::query()
                    ->where('active_revision_parent_id', $research->id)
                    ->latest()
                    ->first();

                if ($existingRevision) {
                    $result = ['revision' => $existingRevision, 'created' => false];
                } else {
                    return $this->databaseConflictResponse('The draft revision changed concurrently. Reload the record before trying again.');
                }
            } elseif ($this->isDeadlock($exception)) {
                return $this->databaseConflictResponse('The draft revision could not be created because another write completed first. Try again.');
            } else {
                throw $exception;
            }
        } catch (Throwable $exception) {
            $this->researchFileStorage->cleanup($copiedObjects);

            throw $exception;
        }

        /** @var Research $revision */
        $revision = $result['revision'];

        if (! $result['created']) {
            return ApiResponse::success(
                'Draft revision already exists.',
                (new ResearchResource($revision->load(['agency', 'uploader'])))->resolve($request),
            );
        }

        return ApiResponse::success(
            'Draft revision created.',
            (new ResearchResource($this->loadResearchResponseRelations($revision)))->resolve($request),
            [],
            201,
        );
    }

    public function files(Request $request, Research $research): JsonResponse
    {
        if (! $this->canAccessAgencyResearch($request, $research)) {
            return ApiResponse::error('This research record is outside your agency scope.', [], 403);
        }

        return ApiResponse::success(
            'Agency research files retrieved.',
            ResearchFileResource::collection(
                $research->files()
                    ->where('agency_id', $request->user()->agency_id)
                    ->whereNull('archived_at')
                    ->latest()
                    ->get(),
            )->resolve($request),
        );
    }

    public function storeFile(StoreResearchFileRequest $request, Research $research): JsonResponse
    {
        return $this->storeMainPdf($request, $research);
    }

    public function parMainPdf(Request $request, Research $research, AuthoritativeMainPdfSelector $selector): JsonResponse
    {
        abort_unless($this->canAccessAgencyResearch($request, $research), 403);
        $state = DB::transaction(function () use ($request, $research, $selector): array {
            $current = Research::query()->where('agency_id', $request->user()->agency_id)
                ->whereKey($research->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->fileTypePolicy->mainFileType($current) === DocumentTypes::PROJECT_ACCOMPLISHMENT, 404);
            try {
                $file = $selector->select($current, (int) $request->user()->agency_id);
            } catch (AuthoritativeMainPdfException) {
                abort(409, 'The report does not have a single available main PDF.');
            }

            return $this->parPdfState($request, $current, $file);
        });

        return ApiResponse::success('Current PAR PDF retrieved.', $state)
            ->header('Cache-Control', 'private, no-store');
    }

    public function replacePARMainPdf(ReplacePARMainPdfRequest $request, Research $research): JsonResponse
    {
        return $this->storeMainPdf($request, $research, $request->validated());
    }

    private function parPdfState(Request $request, Research $research, ResearchFile $file): array
    {
        return [
            'draft_version' => (int) ($research->reportDetail?->draft_version ?? 0),
            'updated_at' => $research->updated_at?->toISOString(),
            'can_replace' => $research->superseded_by_id === null && $request->user()->can('updateAgencyDraft', $research),
            'file' => [
                'id' => $file->id,
                'name' => $file->original_name,
                'size' => $file->size_bytes,
                'type' => $file->mime_type,
                'operation_id' => $file->metadata['par_replacement']['operation_id'] ?? null,
            ],
        ];
    }

    private function storeMainPdf(StoreResearchFileRequest $request, Research $research, ?array $replacement = null): JsonResponse
    {
        if ($replacement !== null) {
            try {
                $this->researchUploadCommitter->replacementTarget($research, (int) $replacement['expected_draft_version'], (int) $replacement['expected_main_file_id']);
            } catch (UploadConstraintException $exception) {
                return $this->uploadConstraintResponse($exception);
            }
        }

        $uploadedFile = $request->file('file');
        $checksum = hash_file('sha256', $uploadedFile->getRealPath());

        if ($research->files()
            ->whereNull('archived_at')
            ->where('status', 'active')
            ->where('checksum', $checksum)
            ->exists()
        ) {
            return ApiResponse::error(
                'This PDF has already been uploaded for this research record.',
                ['file' => ['This PDF has already been uploaded for this research record.']],
                422,
            );
        }

        $canonicalFileType = $this->fileTypePolicy->mainFileType($research);

        if ($replacement === null && in_array($canonicalFileType, ResearchFileTypePolicy::REPORT_MAIN_FILE_TYPES, true)
            && $research->files()
                ->whereNull('report_highlight_id')
                ->whereNull('archived_at')
                ->where('status', 'active')
                ->whereIn('file_type', ResearchFileTypePolicy::REPORT_MAIN_FILE_TYPES)
                ->exists()
        ) {
            return ApiResponse::error(
                'An active main PDF already exists. Remove it before uploading a replacement.',
                ['file' => ['An active main PDF already exists. Remove it before uploading a replacement.']],
                409,
            );
        }

        $storedName = (string) Str::uuid().'.'.($replacement === null ? $uploadedFile->getClientOriginalExtension() : 'pdf');
        $quarantineDisk = (string) config('rikms.uploads.quarantine_disk', 'upload_quarantine');
        $storageDisk = (string) config('rikms.uploads.storage_disk', 'private_uploads');
        try {
            $quarantinePath = $uploadedFile->storeAs('research/quarantine', $storedName, $quarantineDisk);
        } catch (Throwable $exception) {
            if ($replacement === null) {
                throw $exception;
            }
            $quarantinePath = false;
        }

        if (! is_string($quarantinePath) || $quarantinePath === '') {
            if ($replacement !== null) {
                $this->cleanupQuarantine($research, $quarantineDisk, 'research/quarantine/'.$storedName, 'staging_failed');
            }

            return ApiResponse::error('The uploaded PDF could not be staged safely. Please try again.', [], 500);
        }

        try {
            $scannedUpload = $this->uploadSecurityScanner->scanStoredFile($quarantineDisk, $quarantinePath);
            if ($replacement !== null && (! is_string($checksum)
                || ! hash_equals($checksum, $scannedUpload->checksum())
                || (int) $uploadedFile->getSize() !== $scannedUpload->size())) {
                $scannedUpload->close();
                throw new MalwareScanException('staged_content_changed');
            }
            $scan = $scannedUpload->result();
        } catch (Throwable $exception) {
            $reason = $exception instanceof MalwareScanException ? $exception->reason : 'scan_failed';
            $this->logScannerFailure($request, $research, $quarantinePath, $reason);
            $this->cleanupQuarantine($research, $quarantineDisk, $quarantinePath, 'scanner_error');
            $this->auditRejectedUpload($request, $research, $uploadedFile->getClientOriginalName(), $uploadedFile->getSize(), $checksum, [
                'status' => 'scanner_error',
                'engine' => (string) config('rikms.uploads.malware_scanner', 'none'),
            ]);

            $message = $this->scannerFailureMessage($reason);

            return ApiResponse::error(
                $message,
                ['file' => [$message]],
                422,
            );
        }

        if (! $scan['clean']) {
            $scannedUpload->close();
            Log::warning('Upload rejected after malware detection.', [
                'event' => 'upload.infected_file',
                'research_id' => $research->id,
                'agency_id' => $research->agency_id,
                'engine' => $scan['engine'],
                'signature_count' => count($scan['signatures']),
                'quarantine_path_hash' => hash('sha256', $quarantinePath),
            ]);
            $this->cleanupQuarantine($research, $quarantineDisk, $quarantinePath, 'infected');
            $this->auditRejectedUpload($request, $research, $uploadedFile->getClientOriginalName(), $uploadedFile->getSize(), $checksum, $scan);

            $encrypted = in_array('encrypted-pdf', $scan['signatures'], true);

            return ApiResponse::error(
                $encrypted
                    ? 'Password-protected or encrypted PDFs are not supported during the pilot release.'
                    : 'The uploaded file could not be accepted because it failed the document safety check.',
                ['file' => [$encrypted
                    ? 'Password-protected or encrypted PDFs are not supported during the pilot release.'
                    : 'The uploaded file could not be accepted because it failed the document safety check.']],
                422,
            );
        }

        $checksum = $scannedUpload->checksum();
        $scannedSize = $scannedUpload->size();
        $path = 'research/'.$research->id.'/'.$storedName;

        if (! $this->quarantinedUploadStorage->promoteScanned($scannedUpload, $quarantineDisk, $quarantinePath, $storageDisk, $path)) {
            Log::error('Clean upload could not be promoted from quarantine.', [
                'event' => 'upload.promotion_failed',
                'research_id' => $research->id,
                'agency_id' => $research->agency_id,
                'quarantine_disk' => $quarantineDisk,
                'storage_disk' => $storageDisk,
                'quarantine_path_hash' => hash('sha256', $quarantinePath),
                'destination_path_hash' => hash('sha256', $path),
            ]);
            $this->cleanupQuarantine($research, $quarantineDisk, $quarantinePath, 'promotion_failed');

            AuditLogger::record($request, 'research_file.storage_failed', null, null, null, [
                'research_id' => $research->id,
                'agency_id' => $research->agency_id,
                'original_name' => $uploadedFile->getClientOriginalName(),
                'checksum' => $checksum,
            ]);

            return ApiResponse::error(
                'The uploaded PDF could not be stored safely. Please try again.',
                ['file' => ['The uploaded PDF could not be stored safely. Please try again.']],
                500,
            );
        }

        $aiEnabled = $this->settings->aiProcessingEnabled();

        try {
            $attributes = [
                'original_name' => $uploadedFile->getClientOriginalName(),
                'stored_name' => $storedName,
                'disk' => $storageDisk,
                'path' => $path,
                'mime_type' => $uploadedFile->getMimeType(),
                'extension' => $uploadedFile->getClientOriginalExtension(),
                'size_bytes' => $scannedSize,
                'checksum' => $checksum,
                'file_type' => $canonicalFileType,
                'visibility' => $request->validated('visibility', 'private'),
                'access_level' => $request->validated('access_level', 'restricted'),
                'status' => 'active',
                'metadata' => [
                    'document_type' => $this->documentTypeResolver->resolve($research),
                    'security_scan' => [
                        'status' => 'passed',
                        'engine' => $scan['engine'],
                        'signatures' => $scan['signatures'],
                        'scanned_at' => $scan['scanned_at'],
                        'malware_scanner' => $scan['malware_scanner'],
                    ],
                    'ai_processing' => $aiEnabled
                        ? [
                            'pdf_parsing' => ['status' => 'queued'],
                            'ai_metadata' => ['status' => 'queued'],
                            'sdg_classification' => ['status' => 'queued'],
                        ]
                        : [
                            'pdf_parsing' => ['status' => 'skipped', 'message' => 'AI-assisted processing is currently disabled.'],
                            'ai_metadata' => ['status' => 'skipped', 'message' => 'AI-assisted processing is currently disabled.'],
                            'sdg_classification' => ['status' => 'skipped', 'message' => 'AI-assisted processing is currently disabled.'],
                        ],
                ],
                'uploaded_at' => now(),
            ];
            $researchFile = $replacement === null
                ? $this->researchUploadCommitter->commitMain($request, (int) $research->id, $attributes)
                : $this->researchUploadCommitter->replacePARMain($request, (int) $research->id, $attributes, (int) $replacement['expected_draft_version'], (int) $replacement['expected_main_file_id'], $replacement['operation_id']);
        } catch (UploadConstraintException $exception) {
            $this->discardUncommittedMainPdf($storageDisk, $path, $replacement !== null);

            return $this->uploadConstraintResponse($exception);
        } catch (QueryException $exception) {
            $this->discardUncommittedMainPdf($storageDisk, $path, $replacement !== null);

            if ($this->isDeadlock($exception)) {
                return $this->databaseConflictResponse('The upload conflicted with another agency upload. Try again.');
            }

            if ($replacement !== null) {
                return $this->replacementFailed($research, $exception);
            }

            throw $exception;
        } catch (Throwable $exception) {
            $this->discardUncommittedMainPdf($storageDisk, $path, $replacement !== null);
            if ($replacement !== null && ! $exception instanceof AuthorizationException) {
                return $this->replacementFailed($research, $exception);
            }

            throw $exception;
        }

        $aiQueueFailed = false;

        if ($aiEnabled) {
            try {
                if ($canonicalFileType === DocumentTypes::PROJECT_ACCOMPLISHMENT) {
                    $dispatch = $this->aiPipelineDispatcher->startPAR((int) $research->id, $request, (int) $researchFile->id, false);
                    $aiQueueFailed = $dispatch['run']['status'] === 'failed';
                } else {
                    $this->aiPipelineDispatcher->dispatch($researchFile);
                }
            } catch (Throwable $exception) {
                app(AiPipelineResultWriter::class)->markAiProcessingFailed(
                    (int) $researchFile->id,
                    'AI processing could not be queued. An administrator may retry it.',
                );
                Log::error('Research upload succeeded but AI processing could not be queued.', [
                    'research_id' => $research->id,
                    'file_id' => $researchFile->id,
                    'error' => $exception->getMessage(),
                ]);
                $aiQueueFailed = true;
            }
        } else {
            app(AiPipelineResultWriter::class)->markAiProcessingSkipped((int) $researchFile->id);
        }

        if ($replacement !== null) {
            return ApiResponse::success(
                $aiQueueFailed ? 'Main PAR PDF replaced. AI processing could not be queued. Retry from AI Metadata.' : 'Main PAR PDF replaced.',
                $this->parPdfState($request, $researchFile->research, $researchFile),
                [],
                201,
            );
        }

        return ApiResponse::success(
            match (true) {
                $aiQueueFailed => 'Research file uploaded, but AI processing could not be queued. An administrator may retry it.',
                $aiEnabled => 'Research file uploaded and AI processing jobs queued.',
                default => 'Research file uploaded. AI-assisted processing is currently disabled.',
            },
            (new ResearchFileResource($researchFile->loadMissing(['research', 'uploader'])))->resolve($request)
                + $this->fileDraftCheckpoint($researchFile),
            [],
            201,
        );
    }

    private function discardUncommittedMainPdf(string $disk, string $path, bool $replacement): void
    {
        if (! $replacement) {
            Storage::disk($disk)->delete($path);

            return;
        }

        try {
            // A disconnected COMMIT can have succeeded on the server. Never remove an object it referenced.
            if (ResearchFile::withTrashed()->useWritePdo()->where('disk', $disk)->where('path', $path)->exists()) {
                return;
            }
            if ($this->quarantinedUploadStorage->cleanup($disk, $path)) {
                return;
            }
        } catch (Throwable) {
            // Leave the object for reconciliation when commit status cannot be verified.
        }
        Log::error('Could not verify cleanup of a replacement PDF.', ['path_hash' => hash('sha256', $path)]);
    }

    private function replacementFailed(Research $research, Throwable $exception): JsonResponse
    {
        Log::error('PAR PDF replacement did not return a confirmed commit.', [
            'research_id' => $research->id,
            'exception' => $exception::class,
        ]);

        return ApiResponse::error('The replacement could not be confirmed. Check the current report before retrying.', [], 500);
    }

    public function downloadFile(Request $request, Research $research, ResearchFile $file): JsonResponse|StreamedResponse
    {
        if ((int) $file->research_id !== (int) $research->id) {
            return ApiResponse::error('The file does not belong to this research record.', [], 404);
        }

        if (! $this->canAccessAgencyResearch($request, $research)) {
            return ApiResponse::error('This research record is outside your agency scope.', [], 403);
        }

        if ($file->agency_id === null || (int) $file->agency_id !== (int) $request->user()->agency_id) {
            return ApiResponse::error('This research file is not available.', [], 404);
        }

        if ($file->archived_at !== null || $file->status !== 'active') {
            return ApiResponse::error('This research file is not available for download.', [], 404);
        }

        if (! Storage::disk($file->disk)->exists($file->path)) {
            return ApiResponse::error('The stored research file could not be found.', [], 404);
        }

        return Storage::disk($file->disk)->download($file->path, $file->original_name);
    }

    public function storeHighlightFile(
        StoreReportHighlightFileRequest $request,
        Research $research,
        ResearchReportHighlight $highlight,
    ): JsonResponse {
        if ((int) $highlight->research_id !== (int) $research->id) {
            return ApiResponse::error('The highlight does not belong to this report.', [], 404);
        }

        if ($highlight->files()->where('status', 'active')->whereNull('archived_at')->count() >= StoreReportHighlightFileRequest::MAX_FILES) {
            return ApiResponse::error(
                'A highlight may have at most '.StoreReportHighlightFileRequest::MAX_FILES.' supporting files.',
                ['file' => ['Remove a supporting file before uploading another.']],
                422,
            );
        }

        $uploadedFile = $request->file('file');
        $checksum = hash_file('sha256', $uploadedFile->getRealPath());

        if ($highlight->files()
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->where('checksum', $checksum)
            ->exists()) {
            return ApiResponse::error(
                'This supporting file has already been uploaded.',
                ['file' => ['This supporting file has already been uploaded.']],
                422,
            );
        }

        $extension = mb_strtolower($uploadedFile->getClientOriginalExtension());
        $storedName = (string) Str::uuid().'.'.$extension;
        $quarantineDisk = (string) config('rikms.uploads.quarantine_disk', 'upload_quarantine');
        $storageDisk = (string) config('rikms.uploads.storage_disk', 'private_uploads');
        $quarantinePath = $uploadedFile->storeAs('research/quarantine', $storedName, $quarantineDisk);

        if (! is_string($quarantinePath) || $quarantinePath === '') {
            return ApiResponse::error('The supporting file could not be staged safely.', [], 500);
        }

        try {
            $scannedUpload = $this->uploadSecurityScanner->scanStoredFile($quarantineDisk, $quarantinePath);
            $scan = $scannedUpload->result();
        } catch (Throwable $exception) {
            $reason = $exception instanceof MalwareScanException ? $exception->reason : 'scan_failed';
            $this->logScannerFailure($request, $research, $quarantinePath, $reason);
            $this->cleanupQuarantine($research, $quarantineDisk, $quarantinePath, 'scanner_error');

            return ApiResponse::error(
                'The supporting file failed the document safety check.',
                ['file' => ['The supporting file failed the document safety check.']],
                422,
            );
        }

        if (! $scan['clean']) {
            $scannedUpload->close();
            $this->cleanupQuarantine($research, $quarantineDisk, $quarantinePath, 'infected');
            $this->auditRejectedUpload($request, $research, $uploadedFile->getClientOriginalName(), $uploadedFile->getSize(), $checksum, $scan);

            return ApiResponse::error(
                'The supporting file failed the document safety check.',
                ['file' => ['The supporting file failed the document safety check.']],
                422,
            );
        }

        $checksum = $scannedUpload->checksum();
        $scannedSize = $scannedUpload->size();
        $path = 'research/'.$research->id.'/highlights/'.$highlight->id.'/'.$storedName;

        if (! $this->quarantinedUploadStorage->promoteScanned($scannedUpload, $quarantineDisk, $quarantinePath, $storageDisk, $path)) {
            $this->cleanupQuarantine($research, $quarantineDisk, $quarantinePath, 'promotion_failed');

            return ApiResponse::error(
                'The supporting file could not be stored safely.',
                ['file' => ['The supporting file could not be stored safely.']],
                500,
            );
        }

        try {
            $researchFile = $this->researchUploadCommitter->commitSupporting(
                $request,
                (int) $research->id,
                (int) $highlight->id,
                StoreReportHighlightFileRequest::MAX_FILES,
                [
                    'original_name' => $uploadedFile->getClientOriginalName(),
                    'stored_name' => $storedName,
                    'disk' => $storageDisk,
                    'path' => $path,
                    'mime_type' => $uploadedFile->getMimeType(),
                    'extension' => $extension,
                    'size_bytes' => $scannedSize,
                    'checksum' => $checksum,
                    'file_type' => 'report-highlight-supporting',
                    'visibility' => 'private',
                    'access_level' => 'restricted',
                    'status' => 'active',
                    'metadata' => [
                        'security_scan' => [
                            'status' => 'passed',
                            'engine' => $scan['engine'],
                            'signatures' => $scan['signatures'],
                            'scanned_at' => $scan['scanned_at'],
                            'malware_scanner' => $scan['malware_scanner'],
                        ],
                    ],
                    'uploaded_at' => now(),
                ],
            );
        } catch (UploadConstraintException $exception) {
            Storage::disk($storageDisk)->delete($path);

            return $this->uploadConstraintResponse($exception);
        } catch (QueryException $exception) {
            Storage::disk($storageDisk)->delete($path);

            if ($this->isDeadlock($exception)) {
                return $this->databaseConflictResponse('The supporting upload conflicted with another agency upload. Try again.');
            }

            throw $exception;
        } catch (Throwable $exception) {
            Storage::disk($storageDisk)->delete($path);
            throw $exception;
        }

        return ApiResponse::success(
            'Highlight supporting file uploaded.',
            (new ResearchFileResource($researchFile))->resolve($request) + $this->fileDraftCheckpoint($researchFile),
            [],
            201,
        );
    }

    private function fileDraftCheckpoint(ResearchFile $file): array
    {
        if (! $file->research?->relationLoaded('reportDetail')
            || $this->fileTypePolicy->mainFileType($file->research) !== DocumentTypes::PROJECT_ACCOMPLISHMENT) {
            return [];
        }

        return [
            'draft_version' => $file->research->reportDetail->draft_version,
            'draft_updated_at' => $file->research->updated_at?->toISOString(),
        ];
    }

    public function destroyFile(DeleteResearchFileRequest $request, Research $research, ResearchFile $file): JsonResponse
    {
        if ((int) $file->research_id !== (int) $research->id) {
            return ApiResponse::error('The file does not belong to this research record.', [], 404);
        }

        try {
            $checkpoint = DB::transaction(function () use ($request, $research, $file): array {
                $version = null;
                $current = null;
                if ($this->fileTypePolicy->mainFileType($research) === DocumentTypes::PROJECT_ACCOMPLISHMENT) {
                    $current = Research::query()->whereKey($research->id)->lockForUpdate()->firstOrFail();
                    abort_unless($request->user()->can('updateAgencyDraft', $current), 403);
                    $version = $this->researchUploadCommitter->lockPARFileVersion($request, $current);
                    $file = ResearchFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
                    abort_unless($file->status === 'active' && $file->archived_at === null, 409, 'The file is no longer active.');
                }
                $oldValues = $file->only(['status', 'path', 'archived_at']);
                ArchiveRecord::create([
                    'archivable_type' => $file->getMorphClass(),
                    'archivable_id' => $file->id,
                    'archived_by' => $request->user()->id,
                    'reason' => 'Removed by agency administrator.',
                    'metadata' => ['previous_status' => $file->status, 'scope' => 'agency'],
                    'archived_at' => now(),
                ]);
                $file->update([
                    'status' => 'archived',
                    'archived_at' => now(),
                    'archived_by' => $request->user()->id,
                    'archive_reason' => 'Removed by agency administrator.',
                ]);

                if ($version !== null) {
                    $this->researchUploadCommitter->advancePARFileVersion($current, $version);
                    $this->requiredAuditWriter->record($request, 'research_file.archived', $file, $oldValues, $file->only(['status', 'archived_at']), [
                        'draft_version' => $version + 1,
                    ]);

                    return $this->fileDraftCheckpoint($file->setRelation('research', $current));
                }

                AuditLogger::record(
                    $request,
                    'research_file.archived',
                    $file,
                    $oldValues,
                    $file->fresh()?->only(['status', 'path', 'archived_at']),
                );

                return [];
            });
        } catch (UploadConstraintException $exception) {
            return $this->uploadConstraintResponse($exception);
        }

        return ApiResponse::success('Research file moved to the archive.', $checkpoint === [] ? null : $checkpoint);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function researchPayload(array $validated): array
    {
        if (array_key_exists('sdg_tags', $validated) && ! array_key_exists('sdgs', $validated)) {
            $validated['sdgs'] = $validated['sdg_tags'];
        }

        unset($validated['sdg_tags']);

        if (array_key_exists('public_metadata', $validated)) {
            $validated['public_metadata'] = PublicMetadata::normalizeMetadataEntries($validated['public_metadata']);
        }

        if (array_key_exists('public_metadata_fields', $validated)) {
            $validated['public_metadata_fields'] = PublicMetadata::normalizeFieldList($validated['public_metadata_fields']);
        } elseif (array_key_exists('public_metadata', $validated)) {
            $validated['public_metadata_fields'] = PublicMetadata::fieldListFromMetadata($validated['public_metadata']);
        }

        return collect($validated)->only([
            'title',
            'abstract',
            'authors',
            'publication_year',
            'category',
            'sdgs',
            'keywords',
            'public_metadata',
            'public_metadata_fields',
            'par_supplementary_metadata',
            'access_level',
            'embargo_until',
            'external_url',
            'research_owner_name',
            'research_owner_email',
            'notify_owner_access_requests',
            'notify_owner_research_inquiries',
            'send_owner_copy_to_admin',
        ])->all();
    }

    private function assertSupplementaryMetadataScope(array $validated, bool $isPAR): void
    {
        if (! $isPAR && array_key_exists('par_supplementary_metadata', $validated)) {
            throw ValidationException::withMessages([
                'par_supplementary_metadata' => ['Supplementary draft metadata is available for PAR only.'],
            ]);
        }
    }

    private function auditRejectedUpload(
        Request $request,
        Research $research,
        string $originalName,
        int $size,
        string $checksum,
        array $scan,
    ): void {
        $metadata = [
            'research_id' => $research->id,
            'agency_id' => $research->agency_id,
            'original_name' => $originalName,
            'size_bytes' => $size,
            'checksum' => $checksum,
            'security_scan' => $scan,
        ];

        AuditLogger::record($request, 'research_file.security_rejected', null, null, null, $metadata);
        SecurityEventLogger::record($request, 'upload.security_rejected', $request->user(), 'high', $metadata);
    }

    private function cleanupQuarantine(Research $research, string $disk, string $path, string $reason): void
    {
        if ($this->quarantinedUploadStorage->cleanup($disk, $path)) {
            return;
        }

        Log::warning('Quarantined upload cleanup failed.', [
            'event' => 'upload.quarantine_cleanup_failed',
            'research_id' => $research->id,
            'agency_id' => $research->agency_id,
            'disk' => $disk,
            'reason' => $reason,
            'quarantine_path_hash' => hash('sha256', $path),
        ]);
    }

    private function logScannerFailure(Request $request, Research $research, string $path, string $reason): void
    {
        $context = [
            'event' => $reason === 'unavailable' ? 'upload.scanner_unavailable' : 'upload.scan_failed',
            'research_id' => $research->id,
            'agency_id' => $research->agency_id,
            'user_id' => $request->user()?->id,
            'scanner' => (string) config('rikms.uploads.malware_scanner', 'unknown'),
            'reason' => $reason,
            'quarantine_path_hash' => hash('sha256', $path),
        ];

        Log::warning(
            $reason === 'unavailable' ? 'Malware scanner unavailable.' : 'Malware scan failed.',
            $context,
        );
    }

    /** @param array<int, array{disk: string, path: string}> $copiedObjects */
    private function copyReportDataToRevision(Research $source, Research $revision, array &$copiedObjects): void
    {
        $source->loadMissing(['reportDetail', 'performanceItems', 'reportHighlights.files', 'parIssues', 'parCorrectiveActions', 'parNextPeriodActivities']);

        if ($source->reportDetail) {
            $revision->reportDetail()->create($source->reportDetail->only([
                'reporting_period',
                'period_start_date',
                'period_end_date',
                'project_start_date',
                'project_end_date',
                'allotted_budget',
                'released_amount',
                'obligated_amount',
                'utilized_amount',
                'physical_accomplishment_percent',
                'financial_as_of_date',
                'period_allotted_budget',
                'period_released_amount',
                'period_obligated_amount',
                'period_utilized_amount',
                'pap_categories',
                'pap_description',
                'beneficiary_sectors',
                'performance_remarks',
                'last_wizard_step',
            ]));
        }

        $source->performanceItems->each(function ($item) use ($revision): void {
            $revision->performanceItems()->create($item->only([
                'project_name',
                'target_value',
                'actual_value',
                'target_numeric_value',
                'actual_numeric_value',
                'cumulative_target_value',
                'cumulative_actual_value',
                'physical_variance',
                'variance_explanation',
                'unit',
                'accomplishment_percentage',
                'project_status',
                'remarks',
                'sort_order',
            ]));
        });

        $issueMap = [];
        $source->parIssues->each(function ($issue) use ($revision, &$issueMap): void {
            $copy = $revision->parIssues()->create($issue->only(['description', 'impact', 'status', 'sort_order']));
            $issueMap[(int) $issue->id] = (int) $copy->id;
        });

        $source->parCorrectiveActions->each(function ($action) use ($revision, $issueMap): void {
            $revision->parCorrectiveActions()->create(array_merge(
                $action->only(['description', 'owner', 'due_date', 'status', 'sort_order']),
                ['par_issue_id' => $action->par_issue_id ? ($issueMap[(int) $action->par_issue_id] ?? null) : null],
            ));
        });

        $source->parNextPeriodActivities->each(function ($activity) use ($revision): void {
            $revision->parNextPeriodActivities()->create($activity->only(['activity', 'target_value', 'target_unit', 'due_date', 'sort_order']));
        });

        $source->reportHighlights->each(function (ResearchReportHighlight $highlight) use ($revision): void {
            $revisionHighlight = $revision->reportHighlights()->create($highlight->only([
                'title',
                'description',
                'is_featured',
                'sort_order',
            ]));

            $highlight->files->each(function (ResearchFile $file) use ($revision, $revisionHighlight, &$copiedObjects): void {
                $copy = $this->researchFileStorage->copyForRevision($file, (int) $revision->id, (int) $revisionHighlight->id);
                $copiedObjects[] = ['disk' => $file->disk, 'path' => $copy['path']];

                $revision->files()->create(array_merge($file->only([
                    'agency_id',
                    'uploaded_by',
                    'original_name',
                    'stored_name',
                    'disk',
                    'path',
                    'mime_type',
                    'extension',
                    'size_bytes',
                    'checksum',
                    'file_type',
                    'visibility',
                    'access_level',
                    'status',
                    'metadata',
                    'uploaded_at',
                ]), [
                    'report_highlight_id' => $revisionHighlight->id,
                    'stored_name' => $copy['stored_name'],
                    'path' => $copy['path'],
                ]));
            });
        });
    }

    private function loadResearchResponseRelations(Research $research): Research
    {
        return Research::query()
            ->with(['agency', 'uploader', 'latestModerationDecision.reviewer', 'files', 'reportDetail', 'performanceItems', 'reportHighlights.files', 'parIssues', 'parCorrectiveActions', 'parNextPeriodActivities'])
            ->findOrFail($research->id);
    }

    private function canAccessAgencyResearch(Request $request, Research $research): bool
    {
        return $request->user()?->isSuperAdmin() === true
            || (
                $request->user()?->agency_id !== null
                && (int) $request->user()->agency_id === (int) $research->agency_id
            );
    }

    private function uploadConstraintResponse(UploadConstraintException $exception): JsonResponse
    {
        return ApiResponse::error(
            $exception->getMessage(),
            [$exception->field => [$exception->getMessage()]],
            $exception->statusCode,
        );
    }

    private function scannerFailureMessage(string $reason): string
    {
        return match ($reason) {
            'unavailable' => 'The document safety scanner is temporarily unavailable. Try again later.',
            'timeout' => 'The document safety scan timed out. Try again.',
            'malformed_response' => 'The document safety scanner returned an invalid response. Try again later.',
            default => 'The uploaded file could not be accepted because the document safety check failed.',
        };
    }

    private function databaseConflictResponse(string $message): JsonResponse
    {
        return ApiResponse::error($message, [
            'conflict' => [$message],
        ], 409);
    }

    private function isConstraintViolation(QueryException $exception, string $constraint): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $message = mb_strtolower($exception->getMessage());

        return in_array($sqlState, ['23000', '23505', '19'], true)
            && (
                str_contains($message, mb_strtolower($constraint))
                || str_contains($message, 'active_revision_parent_id')
            );
    }

    private function isDeadlock(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return in_array($sqlState, ['40001', '40P01'], true)
            || in_array($driverCode, [1205, 1213], true);
    }

    private function notifyAgencyResearchCreated(Research $research): void
    {
        if (! $this->settings->systemNotificationsEnabled()) {
            return;
        }

        UserNotificationPreferences::agencyAdmins(
            (int) $research->agency_id,
            'notifyNewResearchUploads',
        )->each(function ($user) use ($research): void {
            Notification::create([
                'user_id' => $user->id,
                'agency_id' => $research->agency_id,
                'type' => 'research.created',
                'title' => 'New research record',
                'message' => 'A new research record was created in your agency repository.',
                'data' => [
                    'research_id' => $research->id,
                    'status' => $research->status,
                ],
                'action_url' => '/agency/research/'.$research->id,
                'priority' => 'normal',
                'status' => Statuses::NOTIFICATION_UNREAD,
            ]);
        });
    }
}
