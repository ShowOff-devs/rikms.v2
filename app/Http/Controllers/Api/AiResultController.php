<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\AiResultApplicationException;
use App\Exceptions\AuthoritativeMainPdfException;
use App\Http\Controllers\Controller;
use App\Jobs\ClassifyResearchSdgJob;
use App\Jobs\ExtractResearchMetadataJob;
use App\Jobs\ParsePdfDocumentJob;
use App\Models\AuditLog;
use App\Models\Mongo\AiMetadata;
use App\Models\Mongo\PdfParsingResult;
use App\Models\Mongo\SdgClassification;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Services\AiPipelineDispatcher;
use App\Services\AiPipelineRunManager;
use App\Services\AuthoritativeMainPdfSelector;
use App\Services\PlatformSettingsService;
use App\Services\Reports\DocumentTypeResolver;
use App\Services\Reports\PARAiMetadataAvailability;
use App\Services\RequiredAuditWriter;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class AiResultController extends Controller
{
    public function __construct(
        private readonly AuthoritativeMainPdfSelector $mainPdfSelector,
        private readonly RequiredAuditWriter $requiredAuditWriter,
        private readonly AiPipelineRunManager $pipelineRuns,
        private readonly AiPipelineDispatcher $pipelineDispatcher,
        private readonly PARAiMetadataAvailability $parMetadataAvailability,
    ) {}

    private const SDG_NAMES = [
        1 => 'No Poverty',
        2 => 'Zero Hunger',
        3 => 'Good Health and Well-being',
        4 => 'Quality Education',
        5 => 'Gender Equality',
        6 => 'Clean Water and Sanitation',
        7 => 'Affordable and Clean Energy',
        8 => 'Decent Work and Economic Growth',
        9 => 'Industry, Innovation and Infrastructure',
        10 => 'Reduced Inequalities',
        11 => 'Sustainable Cities and Communities',
        12 => 'Responsible Consumption and Production',
        13 => 'Climate Action',
        14 => 'Life Below Water',
        15 => 'Life on Land',
        16 => 'Peace, Justice and Strong Institutions',
        17 => 'Partnerships for the Goals',
    ];

    public function agencyPdfParsingResult(Request $request, Research $research): JsonResponse
    {
        if (! $this->canViewAgencyResearch($request, $research)) {
            return ApiResponse::error('This research record is outside your agency scope.', [], 403);
        }

        return ApiResponse::success(
            'Agency PDF parsing result retrieved.',
            $this->pdfPayload($research, false),
        );
    }

    public function agencyAiMetadata(Request $request, Research $research): JsonResponse
    {
        if (! $this->canViewAgencyResearch($request, $research)) {
            return ApiResponse::error('This research record is outside your agency scope.', [], 403);
        }

        return ApiResponse::success(
            'Agency AI metadata retrieved.',
            $this->metadataPayload($research, false),
        );
    }

    public function agencySdgClassification(Request $request, Research $research): JsonResponse
    {
        if (! $this->canViewAgencyResearch($request, $research)) {
            return ApiResponse::error('This research record is outside your agency scope.', [], 403);
        }

        return ApiResponse::success(
            'Agency SDG classification retrieved.',
            $this->sdgPayload($research, false),
        );
    }

    public function agencyAiResults(Request $request, Research $research): JsonResponse
    {
        if (! $this->canViewAgencyResearch($request, $research)) {
            return ApiResponse::error('This research record is outside your agency scope.', [], 403);
        }

        return ApiResponse::success('Agency AI results retrieved.', $this->aiResultsData($research, $request));
    }

    public function agencyProcessAiResults(Request $request, Research $research): JsonResponse
    {
        $actor = $request->user();

        if (! $actor?->isActive()
            || ! $actor->isAgencyAdmin()
            || $actor->agency_id === null
            || (int) $research->agency_id !== (int) $actor->agency_id) {
            throw new AuthorizationException;
        }

        if (! app(PlatformSettingsService::class)->aiProcessingEnabled()) {
            return ApiResponse::error('AI-assisted processing is currently disabled.', [
                'code' => 'AI_PROCESSING_DISABLED',
            ], 503);
        }

        if (app(DocumentTypeResolver::class)->resolve($research) === 'project-accomplishment') {
            try {
                $result = $this->pipelineDispatcher->startPAR((int) $research->id, $request);
            } catch (AuthoritativeMainPdfException $exception) {
                return ApiResponse::error($exception->getMessage(), ['code' => [$exception->reason]], $exception->reason === 'AMBIGUOUS_MAIN_PDF' ? 409 : 422);
            }

            if ($result['run']['status'] === 'failed') {
                return ApiResponse::error('AI processing could not be queued. Try again later.', ['code' => ['AI_QUEUE_DISPATCH_FAILED']], 503);
            }

            return ApiResponse::success('PAR AI processing status retrieved.', $this->safeProcessingRun($result['run'], $result['reused']), [], 202);
        }

        if (config('queue.default') === 'sync') {
            return ApiResponse::error('Asynchronous AI processing is not configured.', [
                'code' => ['AI_QUEUE_UNAVAILABLE'],
            ], 503);
        }

        try {
            $result = DB::transaction(function () use ($request, $research): array {
                $actor = $request->user();
                $lockedResearch = Research::query()
                    ->whereKey($research->id)
                    ->where('agency_id', $actor?->agency_id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedResearch
                    || ! $actor?->isActive()
                    || ! $actor->isAgencyAdmin()
                    || ! $actor->can('updateAgencyDraft', $lockedResearch)) {
                    throw new AuthorizationException;
                }

                $file = $this->mainPdfSelector->select($lockedResearch, (int) $actor->agency_id, true);
                $runId = $this->pipelineRuns->runId($lockedResearch, $file);
                $existing = $this->pipelineRuns->run($file);
                $reused = is_array($existing)
                    && hash_equals((string) ($existing['id'] ?? ''), $runId)
                    && in_array((string) ($existing['status'] ?? ''), ['queued', 'processing', 'completed'], true);

                if ($reused) {
                    return compact('lockedResearch', 'file', 'existing', 'reused');
                }

                $run = $this->pipelineRuns->queuedRun($lockedResearch, $file, (int) $actor->id);
                $metadata = $file->metadata ?? [];
                $metadata['ai_processing'] = is_array($metadata['ai_processing'] ?? null) ? $metadata['ai_processing'] : [];
                $metadata['ai_processing']['run'] = $run;
                $file->forceFill(['metadata' => $metadata])->save();

                $this->requiredAuditWriter->record(
                    $request,
                    'ai_processing.queued',
                    $lockedResearch,
                    null,
                    ['processing_id' => $runId, 'status' => 'queued'],
                    [
                        'file_id' => (int) $file->id,
                        'file_checksum' => $file->checksum,
                        'queue' => AiPipelineRunManager::QUEUE,
                    ],
                );

                return [
                    'lockedResearch' => $lockedResearch,
                    'file' => $file,
                    'existing' => $run,
                    'reused' => false,
                ];
            }, 3);
        } catch (AuthoritativeMainPdfException $exception) {
            return ApiResponse::error($exception->getMessage(), [
                'code' => [$exception->reason],
            ], $exception->reason === 'AMBIGUOUS_MAIN_PDF' ? 409 : 422);
        }

        $file = $result['file'];
        $run = $result['existing'];

        if (! $result['reused']) {
            $uploadedBy = $file->uploaded_by ? (int) $file->uploaded_by : (int) $request->user()->id;

            try {
                Bus::chain([
                    new ParsePdfDocumentJob($research->id, (int) $file->id, $research->agency_id, $uploadedBy, (string) $file->checksum),
                    new ExtractResearchMetadataJob($research->id, (int) $file->id, $research->agency_id, $uploadedBy, (string) $file->checksum),
                    new ClassifyResearchSdgJob($research->id, (int) $file->id, $research->agency_id, $uploadedBy, (string) $file->checksum),
                ])->onConnection((string) config('queue.default'))
                    ->onQueue(AiPipelineRunManager::QUEUE)
                    ->dispatch();
            } catch (Throwable $exception) {
                $this->pipelineRuns->failStage((int) $file->id, (string) $file->checksum, 'pdf_parsing', 'Queue dispatch failed.');

                Log::error('AI pipeline dispatch failed.', [
                    'research_id' => $research->id,
                    'file_id' => $file->id,
                    'processing_id' => $run['id'],
                    'error' => $exception->getMessage(),
                ]);

                return ApiResponse::error('AI processing could not be queued. Try again later.', [
                    'code' => ['AI_QUEUE_DISPATCH_FAILED'],
                ], 503);
            }
        }

        return ApiResponse::success(
            $result['reused'] ? 'Existing AI processing run reused.' : 'AI processing queued.',
            $this->safeProcessingRun($run, (bool) $result['reused']),
            [],
            202,
        );
    }

    public function agencyProcessingStatus(Request $request, Research $research, string $processing): JsonResponse
    {
        $actor = $request->user();

        if (! $actor?->isActive()
            || ! $actor->isAgencyAdmin()
            || $actor->agency_id === null
            || (int) $research->agency_id !== (int) $actor->agency_id) {
            throw new AuthorizationException;
        }

        $file = ResearchFile::query()
            ->where('research_id', $research->id)
            ->where('agency_id', $actor->agency_id)
            ->where('metadata->ai_processing->run->id', $processing)
            ->first();
        $run = $file ? $this->pipelineRuns->run($file) : null;

        if (! $file || ! $run) {
            return ApiResponse::error('AI processing run was not found.', [], 404);
        }

        try {
            $current = $this->mainPdfSelector->select($research, (int) $actor->agency_id);

            if ((int) $current->id !== (int) $file->id
                || ! hash_equals(strtolower((string) $current->checksum), strtolower((string) ($run['file_checksum'] ?? '')))) {
                $run['status'] = 'stale';
            }
        } catch (AuthoritativeMainPdfException) {
            $run['status'] = 'stale';
        }

        if ($file->file_type === 'project-accomplishment' && $run['status'] !== 'stale') {
            $run = $this->pipelineDispatcher->reconcilePAR($file) ?? $run;
        } elseif (in_array((string) ($run['status'] ?? ''), ['queued', 'processing'], true)) {
            try {
                $updatedAt = Carbon::parse((string) ($run['updated_at'] ?? $run['queued_at'] ?? ''));
                $stalledAfter = max(300, (int) config('rikms.ai_processing.stalled_after_seconds', 1800));

                if ($updatedAt->lt(now()->subSeconds($stalledAfter))) {
                    $run['status'] = 'failed';
                    $run['failed_at'] = now()->toISOString();
                    $stage = collect(AiPipelineRunManager::STAGES)->first(
                        fn (string $name): bool => (string) data_get($run, "stages.{$name}.status") === 'processing',
                    ) ?? collect(AiPipelineRunManager::STAGES)->first(
                        fn (string $name): bool => (string) data_get($run, "stages.{$name}.status") === 'queued',
                    );

                    if ($stage) {
                        $run['stages'][$stage] = [
                            'status' => 'failed',
                            'reason' => 'Processing has not reported progress within the expected window.',
                            'updated_at' => now()->toISOString(),
                        ];
                    }
                }
            } catch (Throwable) {
                // A malformed timestamp is omitted rather than exposing internals.
            }
        }

        return ApiResponse::success('AI processing status retrieved.', $this->safeProcessingRun($run));
    }

    /** @param array<string, mixed> $run */
    private function safeProcessingRun(array $run, bool $reused = false, ?string $metadataState = null): array
    {
        $allowedStatuses = ['queued', 'processing', 'completed', 'failed', 'stalled', 'stale'];
        $status = (string) ($run['status'] ?? 'failed');
        $stages = [];

        foreach (AiPipelineRunManager::STAGES as $stage) {
            $stageData = is_array(data_get($run, "stages.{$stage}"))
                ? data_get($run, "stages.{$stage}")
                : [];
            $stageStatus = (string) ($stageData['status'] ?? 'queued');
            $stages[$stage] = array_filter([
                'status' => in_array($stageStatus, $allowedStatuses, true) ? $stageStatus : 'failed',
                'reason' => isset($stageData['reason'])
                    ? str((string) $stageData['reason'])->limit(160)->toString()
                    : null,
                'updated_at' => $stageData['updated_at'] ?? null,
            ], static fn (mixed $value): bool => $value !== null);
        }

        return array_filter([
            'processing_id' => (string) ($run['id'] ?? ''),
            'status' => in_array($status, $allowedStatuses, true) ? $status : 'failed',
            'queue' => (string) ($run['queue'] ?? AiPipelineRunManager::QUEUE),
            'reused' => $reused,
            'research_id' => isset($run['research_id']) ? (int) $run['research_id'] : null,
            'file_id' => isset($run['file_id']) ? (int) $run['file_id'] : null,
            'queued_at' => $run['queued_at'] ?? null,
            'started_at' => $run['started_at'] ?? null,
            'updated_at' => $run['updated_at'] ?? null,
            'completed_at' => $run['completed_at'] ?? null,
            'failed_at' => $run['failed_at'] ?? null,
            'stages' => $stages,
            'retryable' => in_array($status, ['failed', 'stalled'], true) || $metadataState === 'missing',
            'metadata_result_state' => $metadataState,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private function aiResultsData(Research $research, ?Request $request = null, bool $includeMetadataSource = false): array
    {
        $startedAt = microtime(true);
        $selectionError = null;

        try {
            $file = $this->mainPdfSelector->select($research, $research->agency_id ? (int) $research->agency_id : null);
        } catch (AuthoritativeMainPdfException $exception) {
            $file = null;
            $selectionError = [
                'code' => $exception->reason,
                'message' => $exception->getMessage(),
            ];
        }

        $fileId = $file?->id ? (int) $file->id : null;
        $pdfPayload = $this->pdfSummaryPayload($research, $fileId, $file);
        $metadataPayload = $this->metadataSummaryPayload($research, $fileId, $file);
        $sdgPayload = $this->sdgSummaryPayload($research, $fileId, $file);
        $metadataEvidence = $file?->file_type === 'project-accomplishment'
            ? $this->verifiedPARMetadataEvidence($research, $file, $metadataPayload)
            : null;
        if ($includeMetadataSource) {
            $checksum = strtolower((string) $file?->checksum);
            $metadataPayload['current_pdf_verified'] = $file !== null
                && $checksum !== ''
                && (int) ($metadataPayload['file_id'] ?? 0) === (int) $file->id
                && hash_equals($checksum, strtolower((string) ($metadataPayload['file_checksum'] ?? '')));
        }
        unset($metadataPayload['result_id'], $metadataPayload['file_checksum']);
        $currentRun = $file?->file_type === 'project-accomplishment'
            ? $this->pipelineDispatcher->reconcilePAR($file)
            : null;
        $metadataState = ($currentRun['status'] ?? null) === 'completed'
            ? ($metadataEvidence !== null ? 'available' : $this->parMetadataAvailability->forFile($file))
            : null;

        $this->logAiResultsPayload($research, $metadataPayload, $pdfPayload, $sdgPayload, $startedAt);

        return [
            'research_id' => $research->id,
            'agency_id' => $research->agency_id,
            'status' => $metadataPayload['status'] ?? 'not_available',
            'authoritative_file' => $file ? [
                'id' => (int) $file->id,
                'checksum' => $file->checksum,
            ] : null,
            'file_selection_error' => $selectionError,
            'can_apply' => $file !== null
                && ($request?->user()?->isActive() ?? false)
                && ($request?->user()?->can('updateAgencyDraft', $research) ?? false),
            'draft_version' => $research->reportDetail?->draft_version,
            'updated_at' => $research->updated_at?->toISOString(),
            'pdf_parsing_result' => $pdfPayload,
            'ai_metadata' => $metadataPayload,
            ...($file?->file_type === 'project-accomplishment' ? ['metadata_evidence' => $metadataEvidence] : []),
            ...($file?->file_type === 'project-accomplishment' && $request?->user()?->can('updateAgencyDraft', $research) ? [
                'manual_metadata_availability' => $metadataEvidence === null || ! $this->parMetadataAvailability->hasSuggestions(
                    array_intersect_key($metadataPayload, array_flip(array_map(
                        fn (string $field): string => 'extracted_'.$field,
                        PARAiMetadataAvailability::SUGGESTION_FIELDS,
                    ))),
                )
                    ? $this->parMetadataAvailability->manualFallbackState($file, $currentRun)
                    : null,
            ] : []),
            ...($currentRun ? ['current_processing' => $this->safeProcessingRun($currentRun, metadataState: $metadataState)] : []),
            'sdg_classification' => $sdgPayload,
        ];
    }

    private function verifiedPARMetadataEvidence(Research $research, ResearchFile $file, array $metadata): ?array
    {
        $run = $this->pipelineRuns->run($file);
        $checksum = strtolower((string) $file->checksum);
        $resultId = $metadata['result_id'] ?? null;

        if ($checksum === '' || ! $resultId
            || ($run['status'] ?? null) !== 'completed'
            || data_get($run, 'stages.ai_metadata.status') !== 'completed'
            || ($run['id'] ?? null) !== $this->pipelineRuns->runId($research, $file)
            || (int) ($run['research_id'] ?? 0) !== (int) $research->id
            || (int) ($run['file_id'] ?? 0) !== (int) $file->id
            || strtolower((string) ($run['file_checksum'] ?? '')) !== $checksum
            || (int) ($metadata['file_id'] ?? 0) !== (int) $file->id
            || strtolower((string) ($metadata['file_checksum'] ?? '')) !== $checksum
            || ($metadata['processing_status'] ?? null) !== 'completed') {
            return null;
        }

        $applied = AuditLog::query()
            ->where('event', 'ai_result.applied')
            ->where('auditable_type', $research->getMorphClass())
            ->where('auditable_id', $research->id)
            ->where('metadata->result_id', $resultId)
            ->where('metadata->file_id', (int) $file->id)
            ->where('metadata->file_checksum', $file->checksum)
            ->latest('id')
            ->first();
        $appliedFields = collect($applied?->new_values ?? [])
            ->filter(fn (mixed $value, string $key): bool => $research->{$key} === $value);

        if ($appliedFields->isNotEmpty()) {
            $manualEdits = AuditLog::query()
                ->where('event', 'research.updated')
                ->where('auditable_type', $research->getMorphClass())
                ->where('auditable_id', $research->id)
                ->where('id', '>', $applied->id)
                ->select(['id', 'old_values', 'new_values'])
                ->lazyById();

            foreach ($manualEdits as $edit) {
                $appliedFields = $appliedFields->reject(
                    fn (mixed $value, string $key): bool => ($edit->old_values[$key] ?? null) !== ($edit->new_values[$key] ?? null),
                );

                if ($appliedFields->isEmpty()) {
                    break;
                }
            }
        }

        return [
            'research_id' => (int) $research->id,
            'file_id' => (int) $file->id,
            'checksum' => $checksum,
            'applied_fields' => $appliedFields->keys()->all(),
        ];
    }

    public function agencyReview(Request $request, Research $research, string $result): JsonResponse
    {
        if (! $this->canViewAgencyResearch($request, $research)) {
            return ApiResponse::error('This research record is outside your agency scope.', [], 403);
        }

        return $this->reviewResult($request, $research, $result, false);
    }

    public function agencyApply(Request $request, Research $research, string $result): JsonResponse
    {
        if (! $this->canViewAgencyResearch($request, $research)) {
            return ApiResponse::error('This research record is outside your agency scope.', [], 403);
        }

        return $this->applyResult($request, $research, $result);
    }

    public function adminPdfParsingResult(Request $request, Research $research): JsonResponse
    {
        return ApiResponse::success(
            'Admin PDF parsing result retrieved.',
            $this->pdfPayload($research, true),
        );
    }

    public function adminAiMetadata(Request $request, Research $research): JsonResponse
    {
        return ApiResponse::success(
            'Admin AI metadata retrieved.',
            $this->metadataPayload($research, true),
        );
    }

    public function adminSdgClassification(Request $request, Research $research): JsonResponse
    {
        return ApiResponse::success(
            'Admin SDG classification retrieved.',
            $this->sdgPayload($research, true),
        );
    }

    public function adminAiResults(Request $request, Research $research): JsonResponse
    {
        return ApiResponse::success('Admin AI results retrieved.', $this->aiResultsData($research, $request, includeMetadataSource: true));
    }

    public function adminReview(Request $request, Research $research, string $result): JsonResponse
    {
        return $this->reviewResult($request, $research, $result, true);
    }

    private function canViewAgencyResearch(Request $request, Research $research): bool
    {
        return (int) $research->agency_id === (int) $request->user()->agency_id;
    }

    private function reviewResult(Request $request, Research $research, string $resultId, bool $includeRawPayload, bool $lock = false): JsonResponse
    {
        if (! $lock && app(DocumentTypeResolver::class)->resolve($research) === 'project-accomplishment') {
            return DB::transaction(fn (): JsonResponse => $this->reviewResult(
                $request,
                Research::query()->lockForUpdate()->findOrFail($research->id),
                $resultId,
                $includeRawPayload,
                true,
            ));
        }

        $validated = $request->validate([
            'review_status' => ['required', 'string', Rule::in(['reviewed', 'accepted', 'rejected', 'needs_revision', 'flagged'])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! $includeRawPayload
            && (! $request->user()?->isActive() || ! $request->user()?->can('updateAgencyDraft', $research))) {
            throw new AuthorizationException;
        }

        try {
            $file = $this->mainPdfSelector->select($research, $research->agency_id ? (int) $research->agency_id : null, $lock);
        } catch (AuthoritativeMainPdfException $exception) {
            return ApiResponse::error($exception->getMessage(), ['code' => [$exception->reason]], 409);
        }

        $resolved = $this->resolveMongoResult($research, $resultId);

        if (! $resolved) {
            return ApiResponse::error('AI result was not found for this research record.', [], 404);
        }

        [$resultType, $mongoResult] = $resolved;

        try {
            $this->assertApplicableResultIdentity($mongoResult, $resultType, $research, $file, false);
        } catch (AiResultApplicationException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->errors, $exception->status);
        }

        try {
            $mongoResult->forceFill([
                'review_status' => $validated['review_status'],
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'review_notes' => $validated['notes'] ?? null,
            ])->save();
        } catch (Throwable $exception) {
            Log::warning('Unable to update MongoDB AI review metadata.', [
                'research_id' => $research->id,
                'result_id' => $resultId,
                'error' => $exception->getMessage(),
            ]);

            return ApiResponse::error('Unable to update the AI review metadata.', [], 503);
        }

        AuditLogger::record(
            $request,
            'ai_result.reviewed',
            $research,
            null,
            [
                'result_id' => (string) $mongoResult->getKey(),
                'result_type' => $resultType,
                'review_status' => $validated['review_status'],
            ],
            ['notes' => $validated['notes'] ?? null],
        );

        return ApiResponse::success('AI result reviewed.', [
            'result_id' => (string) $mongoResult->getKey(),
            'result_type' => $resultType,
            'review_status' => $validated['review_status'],
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now()->toISOString(),
            'result' => $this->payloadForResolvedResult($research, $resultType, $mongoResult, $includeRawPayload),
        ]);
    }

    private function applyResult(Request $request, Research $research, string $resultId): JsonResponse
    {
        $validated = $request->validate([
            'fields' => ['required', 'array', 'min:1'],
            'fields.*' => ['string', Rule::in(['title', 'abstract', 'authors', 'keywords', 'category', 'publication_year', 'sdg_tags'])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'expected_draft_version' => ['required_without:expected_updated_at', 'nullable', 'integer', 'min:0'],
            'expected_updated_at' => ['required_without:expected_draft_version', 'nullable', 'date'],
        ]);

        try {
            $applied = DB::transaction(function () use ($request, $research, $resultId, $validated): array {
                $actor = $request->user();
                $lockedResearch = Research::query()
                    ->whereKey($research->id)
                    ->where('agency_id', $actor?->agency_id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedResearch
                    || ! $actor?->isActive()
                    || ! $actor->can('updateAgencyDraft', $lockedResearch)) {
                    throw new AuthorizationException;
                }

                $lockedDetail = $lockedResearch->reportDetail()->lockForUpdate()->first();

                if ($lockedDetail) {
                    if (! array_key_exists('expected_draft_version', $validated)
                        || $validated['expected_draft_version'] === null
                        || (int) $validated['expected_draft_version'] !== (int) $lockedDetail->draft_version) {
                        throw new AiResultApplicationException(
                            'The draft has changed since the AI suggestion was reviewed.',
                            409,
                            ['expected_draft_version' => ['Refresh the draft and review the AI suggestion again.']],
                        );
                    }
                } elseif (! isset($validated['expected_updated_at'])
                    || $lockedResearch->updated_at?->toISOString() !== $validated['expected_updated_at']) {
                    throw new AiResultApplicationException(
                        'The draft has changed since the AI suggestion was reviewed.',
                        409,
                        ['expected_updated_at' => ['Refresh the draft and review the AI suggestion again.']],
                    );
                }

                $file = $this->mainPdfSelector->select($lockedResearch, (int) $actor->agency_id, true);
                $resolved = $this->resolveMongoResult($lockedResearch, $resultId);

                if (! $resolved) {
                    throw new AiResultApplicationException('AI result was not found for this research record.', 404);
                }

                [$resultType, $mongoResult] = $resolved;
                $this->assertApplicableResultIdentity($mongoResult, $resultType, $lockedResearch, $file, true, (int) $actor->id);

                $alreadyApplied = AuditLog::query()
                    ->where('event', 'ai_result.applied')
                    ->where('auditable_type', $lockedResearch->getMorphClass())
                    ->where('auditable_id', $lockedResearch->id)
                    ->where('metadata->result_id', $resultId)
                    ->exists();

                if ($alreadyApplied) {
                    throw new AiResultApplicationException(
                        'This accepted AI result has already been applied.',
                        409,
                        ['result' => ['Refresh the draft before applying another suggestion.']],
                    );
                }

                $updates = $this->officialMetadataUpdates($mongoResult, $resultType, $validated['fields']);

                if ($updates === []) {
                    throw new AiResultApplicationException('No selected AI fields are available to apply.', 422);
                }

                $this->validateOfficialMetadataUpdates($updates);
                $oldValues = $lockedResearch->only(array_keys($updates));
                $lockedResearch->fill($updates);
                $changed = $lockedResearch->isDirty(array_keys($updates));
                $lockedResearch->save();

                if ($lockedDetail && ($changed || $file->file_type !== 'project-accomplishment')) {
                    $lockedDetail->update(['draft_version' => (int) $lockedDetail->draft_version + 1]);
                }

                $this->requiredAuditWriter->record(
                    $request,
                    'ai_result.applied',
                    $lockedResearch,
                    $oldValues,
                    $lockedResearch->fresh()->only(array_keys($updates)),
                    [
                        'result_id' => $resultId,
                        'result_type' => $resultType,
                        'file_id' => (int) $file->id,
                        'file_checksum' => $file->checksum,
                        'fields' => array_keys($updates),
                        'notes' => $validated['notes'] ?? null,
                    ],
                );

                return compact('lockedResearch', 'lockedDetail', 'mongoResult', 'resultType', 'updates');
            }, 3);
        } catch (AuthoritativeMainPdfException $exception) {
            return ApiResponse::error($exception->getMessage(), ['code' => [$exception->reason]], 409);
        } catch (AiResultApplicationException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->errors, $exception->status);
        }

        $lockedResearch = $applied['lockedResearch'];
        $lockedDetail = $applied['lockedDetail'];
        $mongoResult = $applied['mongoResult'];
        $resultType = $applied['resultType'];
        $updates = $applied['updates'];

        $mongoWarning = null;

        try {
            $updated = $mongoResult->newQuery()
                ->whereKey($mongoResult->getKey())
                ->where('review_status', 'accepted')
                ->where('reviewed_by', $request->user()->id)
                ->update([
                    'review_status' => 'applied',
                    'reviewed_by' => $request->user()->id,
                    'reviewed_at' => now(),
                    'review_notes' => $validated['notes'] ?? null,
                ]);

            if ($updated !== 1) {
                throw new \RuntimeException('The accepted MongoDB review state changed before it could be marked applied.');
            }
        } catch (Throwable $exception) {
            $mongoWarning = 'Official metadata was applied, but MongoDB review metadata could not be updated.';
            Log::warning('Unable to update MongoDB AI apply metadata after relational apply.', [
                'research_id' => $research->id,
                'result_id' => $resultId,
                'error' => $exception->getMessage(),
            ]);
        }

        return ApiResponse::success('AI result applied to official research metadata.', [
            'research' => $lockedResearch->refresh()->only(array_merge(['id', 'agency_id', 'status', 'updated_at'], array_keys($updates))),
            'draft_version' => $lockedDetail?->fresh()->draft_version,
            'applied_fields' => array_keys($updates),
            'source' => [
                'result_id' => (string) $mongoResult->getKey(),
                'result_type' => $resultType,
            ],
            'warning' => $mongoWarning,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function pdfPayload(Research $research, bool $includeRawPayload, ?int $fileId = null): array
    {
        $result = $this->latestMongoResult(PdfParsingResult::class, $research, $fileId ?? $this->latestResearchFileId($research));

        if (! $result) {
            return $this->pipelineFallbackPayload($research, 'pdf_parsing_result', 'pdf_parsing', $fileId);
        }

        return $this->pdfPayloadFromResult($research, $result, $includeRawPayload);
    }

    /**
     * @return array<string, mixed>
     */
    private function pdfPayloadFromResult(Research $research, mixed $result, bool $includeRawPayload): array
    {
        return array_filter([
            'research_id' => $research->id,
            'file_id' => $result->file_id,
            'agency_id' => $research->agency_id,
            'result_type' => 'pdf_parsing_result',
            'status' => $result->processing_status ?? 'suggested_unverified',
            'confidence_score' => null,
            'page_count' => $result->page_count,
            'file_name' => $result->file_name,
            'extracted_text_preview' => str((string) $result->extracted_text)->limit(1200)->toString(),
            'sections' => $result->sections ?? [],
            'processing_errors' => $result->processing_errors ?? [],
            'generated_at' => $this->dateToIso($result->processed_at ?? $result->created_at),
            'reviewed_at' => null,
            'reviewed_by' => null,
            'raw_payload' => $includeRawPayload ? [
                'tables' => $result->tables ?? [],
                'figures' => $result->figures ?? [],
                'parser_version' => $result->parser_version,
            ] : null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private function pdfSummaryPayload(Research $research, ?int $fileId, ?ResearchFile $file = null): array
    {
        $result = $this->latestMongoResult(PdfParsingResult::class, $research, $fileId, [
            'research_id',
            'file_id',
            'agency_id',
            'processing_status',
            'page_count',
            'text_length',
            'processing_errors',
            'processed_at',
            'created_at',
        ]);

        if (! $result) {
            return $this->pipelineFallbackPayload($research, 'pdf_parsing_result', 'pdf_parsing', $fileId, $file);
        }

        $status = $result->processing_status ?? 'not_available';

        return array_filter([
            'research_id' => $research->id,
            'file_id' => $result->file_id,
            'agency_id' => $research->agency_id,
            'result_type' => 'pdf_parsing_result',
            'status' => $status,
            'page_count' => $result->page_count,
            'text_length' => $result->text_length,
            'generated_at' => $this->dateToIso($result->processed_at ?? $result->created_at),
            'message' => $status === 'completed'
                ? 'PDF text extracted successfully.'
                : ($this->normalizeJsonArray($result->processing_errors ?? null)[0] ?? null),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private function metadataPayload(Research $research, bool $includeRawPayload, ?int $fileId = null): array
    {
        $result = $this->latestMongoResult(AiMetadata::class, $research, $fileId ?? $this->latestResearchFileId($research));

        if (! $result) {
            return $this->pipelineFallbackPayload($research, 'ai_metadata', 'ai_metadata', $fileId);
        }

        return $this->metadataPayloadFromResult($research, $result, $includeRawPayload);
    }

    /**
     * @return array<string, mixed>
     */
    private function metadataPayloadFromResult(Research $research, mixed $result, bool $includeRawPayload): array
    {
        $processingStatus = $result->processing_status ?? null;
        $reviewStatus = $result->review_status ?? null;
        $authors = $this->normalizeJsonArray($result->authors ?? null);
        $keywords = $this->normalizeJsonArray($result->keywords ?? null);
        $processingErrors = $this->normalizeJsonArray($result->processing_errors ?? null);
        $researchCategory = $result->research_category ?? $result->category ?? null;
        $status = $processingStatus ?: ($reviewStatus ?: 'not_available');

        return array_filter([
            'research_id' => $research->id,
            'file_id' => $result->file_id,
            'agency_id' => $research->agency_id,
            'result_type' => 'ai_metadata',
            'status' => $status,
            'review_status' => $reviewStatus,
            'processing_status' => $processingStatus,
            'confidence_score' => $result->confidence_score,
            'extracted_title' => $result->title,
            'extracted_authors' => $authors,
            'extracted_keywords' => $keywords,
            'extracted_abstract' => $result->abstract,
            'extracted_methodology' => $result->methodology,
            'extracted_review_of_related_literature' => $result->review_of_related_literature,
            'extracted_theoretical_framework' => $result->theoretical_framework,
            'extracted_results_and_discussion' => $result->results_and_discussion,
            'publication_year' => $result->publication_year,
            'research_category' => $researchCategory,
            'extracted_publication_year' => $result->publication_year,
            'extracted_research_category' => $researchCategory,
            'warnings' => $this->normalizeJsonArray($result->warnings ?? null),
            'processing_errors' => $processingErrors,
            'detected_language' => $result->detected_language,
            'generated_at' => $this->dateToIso($result->created_at),
            'reviewed_at' => $this->dateToIso($result->reviewed_at),
            'reviewed_by' => $result->reviewed_by,
            'raw_payload' => $includeRawPayload ? $result->raw_ai_response : null,
            'message' => $processingStatus === 'completed'
                ? 'AI metadata extracted successfully.'
                : null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private function metadataSummaryPayload(Research $research, ?int $fileId, ?ResearchFile $file = null): array
    {
        $result = $this->latestMongoResult(AiMetadata::class, $research, $fileId, [
            'research_id',
            'file_id',
            'file_checksum',
            'agency_id',
            'title',
            'abstract',
            'methodology',
            'review_of_related_literature',
            'theoretical_framework',
            'results_and_discussion',
            'authors',
            'keywords',
            'publication_year',
            'category',
            'research_category',
            'confidence_score',
            'review_status',
            'processing_status',
            'processing_errors',
            'processed_at',
            'created_at',
        ]);

        if (! $result) {
            return $this->pipelineFallbackPayload($research, 'ai_metadata', 'ai_metadata', $fileId, $file);
        }

        return $this->metadataPayloadFromResult($research, $result, false) + [
            'result_id' => $result->getKey() ? (string) $result->getKey() : null,
            'file_checksum' => $result->file_checksum,
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function normalizeJsonArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $metadataPayload
     * @param  array<string, mixed>  $pdfPayload
     * @param  array<string, mixed>  $sdgPayload
     */
    private function logAiResultsPayload(
        Research $research,
        array $metadataPayload,
        array $pdfPayload,
        array $sdgPayload,
        float $startedAt
    ): void {
        $authors = $metadataPayload['extracted_authors'] ?? [];
        $keywords = $metadataPayload['extracted_keywords'] ?? [];

        Log::debug('Agency research AI results payload prepared.', [
            'research_id' => $research->id,
            'agency_id' => $research->agency_id,
            'ai_metadata_found' => ($metadataPayload['status'] ?? 'not_available') !== 'not_available',
            'pdf_parsing_found' => ($pdfPayload['status'] ?? 'not_available') !== 'not_available',
            'sdg_found' => ($sdgPayload['status'] ?? 'not_available') !== 'not_available',
            'ai_metadata_status' => $metadataPayload['status'] ?? 'not_available',
            'ai_metadata_title_exists' => filled($metadataPayload['extracted_title'] ?? null),
            'extracted_authors_count' => is_array($authors) ? count($authors) : 0,
            'extracted_keywords_count' => is_array($keywords) ? count($keywords) : 0,
            'query_duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);
    }

    private function latestResearchFileId(Research $research): ?int
    {
        $file = $this->latestResearchFile($research);

        return $file?->id ? (int) $file->id : null;
    }

    private function latestResearchFile(Research $research): ?ResearchFile
    {
        try {
            return $this->mainPdfSelector->select($research, $research->agency_id ? (int) $research->agency_id : null);
        } catch (AuthoritativeMainPdfException) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function sdgPayload(Research $research, bool $includeRawPayload, ?int $fileId = null): array
    {
        $result = $this->latestMongoResult(SdgClassification::class, $research, $fileId ?? $this->latestResearchFileId($research));

        if (! $result) {
            return $this->pipelineFallbackPayload($research, 'sdg_classification', 'sdg_classification', $fileId);
        }

        return $this->sdgPayloadFromResult($research, $result, $includeRawPayload);
    }

    /**
     * @return array<string, mixed>
     */
    private function sdgPayloadFromResult(Research $research, mixed $result, bool $includeRawPayload): array
    {
        $processingStatus = $result->processing_status ?? null;
        $reviewStatus = $result->review_status ?? null;
        $processingErrors = $this->normalizeJsonArray($result->processing_errors ?? null);
        $suggestedTags = $this->normalizeSdgTags($result->suggested_sdg_tags ?? $result->sdg_results ?? []);
        $primarySdg = $this->normalizeSdgTag($result->primary_sdg ?? null)
            ?? ($suggestedTags[0] ?? null);
        $evidenceKeywords = $this->normalizeStringArray($result->evidence_keywords ?? []);
        $status = $processingStatus ?: ($reviewStatus ?: 'not_available');

        return array_filter([
            'research_id' => $research->id,
            'file_id' => $result->file_id,
            'agency_id' => $research->agency_id,
            'result_type' => 'sdg_classification',
            'status' => $status,
            'processing_status' => $processingStatus,
            'review_status' => $reviewStatus,
            'confidence_score' => $result->confidence_score ?? $result->overall_confidence,
            'suggested_sdg_tags' => $suggestedTags,
            'primary_sdg' => $primarySdg,
            'evidence_keywords' => $evidenceKeywords,
            'processing_errors' => $processingErrors,
            'message' => $processingStatus === 'completed'
                ? 'SDG classification completed.'
                : ($processingErrors[0] ?? null),
            'generated_at' => $this->dateToIso($result->created_at),
            'reviewed_at' => $this->dateToIso($result->reviewed_at),
            'reviewed_by' => $result->reviewed_by,
            'raw_payload' => $includeRawPayload ? $result->raw_ai_response : null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private function sdgSummaryPayload(Research $research, ?int $fileId, ?ResearchFile $file = null): array
    {
        $result = $this->latestMongoResult(SdgClassification::class, $research, $fileId, [
            'research_id',
            'file_id',
            'agency_id',
            'primary_sdg',
            'primary_sdg_label',
            'suggested_sdg_tags',
            'sdg_results',
            'overall_confidence',
            'evidence_keywords',
            'confidence_score',
            'warnings',
            'review_status',
            'processing_status',
            'processing_errors',
            'processed_at',
            'created_at',
        ]);

        if (! $result) {
            return $this->pipelineFallbackPayload($research, 'sdg_classification', 'sdg_classification', $fileId, $file);
        }

        return $this->sdgPayloadFromResult($research, $result, false);
    }

    /**
     * @param  class-string  $modelClass
     * @param  array<int, string>|null  $fields
     */
    private function latestMongoResult(string $modelClass, Research $research, ?int $fileId = null, ?array $fields = null): mixed
    {
        try {
            $query = $modelClass::query()
                ->where('research_id', (int) $research->id);

            if ($research->agency_id !== null) {
                $query->where('agency_id', (int) $research->agency_id);
            }

            if ($fileId !== null) {
                $query->where('file_id', (int) $fileId);
            }

            if ($fields !== null) {
                $query->select($fields);
            }

            return $query
                ->orderByDesc('processed_at')
                ->orderByDesc('created_at')
                ->first();
        } catch (Throwable $exception) {
            Log::warning('Unable to retrieve latest MongoDB AI result.', [
                'model' => $modelClass,
                'research_id' => $research->id,
                'agency_id' => $research->agency_id,
                'file_id' => $fileId,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @return array{0: string, 1: mixed}|null
     */
    private function resolveMongoResult(Research $research, string $resultId): ?array
    {
        foreach ([
            'ai_metadata' => AiMetadata::class,
            'sdg_classification' => SdgClassification::class,
            'pdf_parsing_result' => PdfParsingResult::class,
        ] as $resultType => $modelClass) {
            try {
                $result = $modelClass::query()
                    ->where('research_id', $research->id)
                    ->where('agency_id', $research->agency_id)
                    ->whereKey($resultId)
                    ->first();

                if ($result) {
                    return [$resultType, $result];
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $fields
     * @return array<string, mixed>
     */
    private function officialMetadataUpdates(mixed $result, string $resultType, array $fields): array
    {
        $updates = [];

        foreach (array_unique($fields) as $field) {
            $value = match ($field) {
                'title' => $resultType === 'ai_metadata' ? $result->title : null,
                'abstract' => $resultType === 'ai_metadata' ? $result->abstract : null,
                'authors' => $resultType === 'ai_metadata' ? $result->authors : null,
                'keywords' => $resultType === 'ai_metadata' ? $result->keywords : null,
                'category' => $resultType === 'ai_metadata' ? ($result->category ?? $result->research_category ?? null) : null,
                'publication_year' => $resultType === 'ai_metadata' ? ($result->publication_year ?? null) : null,
                'sdg_tags' => $this->sdgTagsFromResult($result, $resultType),
                default => null,
            };

            if ($value !== null && $value !== [] && $value !== '') {
                $updates[$field === 'sdg_tags' ? 'sdgs' : $field] = $value;
            }
        }

        return $updates;
    }

    private function assertApplicableResultIdentity(
        mixed $result,
        string $resultType,
        Research $research,
        ResearchFile $file,
        bool $requireAccepted,
        ?int $actorId = null,
    ): void {
        if (! in_array($resultType, ['ai_metadata', 'sdg_classification'], true)) {
            throw new AiResultApplicationException('This AI result type cannot update official metadata.', 422);
        }

        if ((int) $result->research_id !== (int) $research->id
            || (int) $result->agency_id !== (int) $research->agency_id
            || (int) $result->file_id !== (int) $file->id
            || ! is_string($result->file_checksum)
            || ! is_string($file->checksum)
            || $result->file_checksum === ''
            || ! hash_equals(strtolower($file->checksum), strtolower($result->file_checksum))) {
            throw new AiResultApplicationException(
                'This AI suggestion was generated from a different or superseded PDF.',
                409,
                ['result' => ['Process and review the current authoritative PDF before applying metadata.']],
            );
        }

        if ((string) $result->processing_status !== 'completed') {
            throw new AiResultApplicationException(
                'Only successfully completed AI suggestions can be reviewed or applied.',
                422,
                ['result' => ['The AI result is pending, failed, or incomplete.']],
            );
        }

        if ((string) $result->review_status === 'applied') {
            throw new AiResultApplicationException('This AI result has already been applied.', 409);
        }

        if ($requireAccepted
            && ((string) $result->review_status !== 'accepted'
                || $result->reviewed_at === null
                || $actorId === null
                || (int) $result->reviewed_by !== $actorId)) {
            throw new AiResultApplicationException(
                'Explicit acceptance of the current AI suggestion is required before application.',
                422,
                ['result' => ['Review and accept this suggestion before applying selected fields.']],
            );
        }
    }

    /** @param array<string, mixed> $updates */
    private function validateOfficialMetadataUpdates(array $updates): void
    {
        Validator::make($updates, [
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'abstract' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'authors' => ['sometimes', 'nullable', 'array', 'max:25'],
            'authors.*' => ['string', 'max:255'],
            'keywords' => ['sometimes', 'nullable', 'array', 'max:25'],
            'keywords.*' => ['string', 'max:100'],
            'category' => ['sometimes', 'nullable', 'string', 'max:120'],
            'publication_year' => ['sometimes', 'nullable', 'integer', 'between:1900,'.((int) now()->addYear()->format('Y'))],
            'sdgs' => ['sometimes', 'nullable', 'array', 'max:17'],
            'sdgs.*' => ['string', 'max:50'],
        ])->validate();
    }

    /**
     * @return array<int, mixed>|null
     */
    private function sdgTagsFromResult(mixed $result, string $resultType): ?array
    {
        if ($resultType !== 'sdg_classification') {
            return null;
        }

        $sdgResults = $this->normalizeSdgTags($result->suggested_sdg_tags ?? $result->sdg_results ?? []);

        return collect($sdgResults)
            ->map(fn (mixed $item): mixed => is_array($item) ? ($item['sdg'] ?? null) : $item)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeSdgTags(mixed $value): array
    {
        return collect($this->normalizeJsonArray($value))
            ->map(fn (mixed $item): ?array => $this->normalizeSdgTag($item))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeSdgTag(mixed $value): ?array
    {
        if (is_string($value)) {
            $number = $this->sdgNumberFromValue($value);

            if ($number === null) {
                return null;
            }

            return [
                'sdg' => 'SDG '.$number,
                'label' => self::SDG_NAMES[$number],
            ];
        }

        if (! is_array($value)) {
            return null;
        }

        $number = $this->sdgNumberFromValue($value['sdg_number'] ?? $value['sdg'] ?? null);

        if ($number === null) {
            return null;
        }

        $label = $value['sdg_name'] ?? $value['label'] ?? self::SDG_NAMES[$number];
        $confidence = $value['confidence_score'] ?? null;
        $reason = $value['reason'] ?? null;

        return array_filter([
            'sdg' => 'SDG '.$number,
            'label' => is_string($label) && trim($label) !== ''
                ? trim($label)
                : self::SDG_NAMES[$number],
            'confidence_score' => is_numeric($confidence) ? (float) $confidence : null,
            'reason' => is_string($reason) && trim($reason) !== '' ? trim($reason) : null,
        ], fn (mixed $item): bool => $item !== null);
    }

    private function sdgNumberFromValue(mixed $value): ?int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $number = (int) $value;
        } elseif (is_string($value) && preg_match('/\d+/u', $value, $matches) === 1) {
            $number = (int) $matches[0];
        } else {
            return null;
        }

        return isset(self::SDG_NAMES[$number]) ? $number : null;
    }

    /**
     * @return array<int, string>
     */
    private function normalizeStringArray(mixed $value): array
    {
        return collect($this->normalizeJsonArray($value))
            ->filter(fn (mixed $item): bool => is_string($item) && trim($item) !== '')
            ->map(fn (string $item): string => trim($item))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadForResolvedResult(Research $research, string $resultType, mixed $result, bool $includeRawPayload): array
    {
        return match ($resultType) {
            'ai_metadata' => $this->metadataPayloadFromResult($research, $result, $includeRawPayload),
            'sdg_classification' => $this->sdgPayloadFromResult($research, $result, $includeRawPayload),
            'pdf_parsing_result' => $this->pdfPayloadFromResult($research, $result, $includeRawPayload),
            default => $this->emptyPayload($research, $resultType),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function pipelineFallbackPayload(
        Research $research,
        string $resultType,
        string $pipeline,
        ?int $fileId = null,
        ?ResearchFile $file = null
    ): array {
        $file ??= $this->fileForPipelineFallback($research, $fileId);
        $entry = $this->pipelineStatusEntry($file?->metadata ?? null, $pipeline);

        if (! $file || ! $entry) {
            return $this->emptyPayload($research, $resultType, $fileId);
        }

        $status = $this->normalizePipelineStatus($entry['status'] ?? 'queued');
        $message = $this->pipelineStatusMessage($pipeline, $status, $entry['message'] ?? null);
        $processingErrors = $status === 'failed' && $message ? [$message] : [];

        return [
            'research_id' => $research->id,
            'file_id' => (int) $file->id,
            'agency_id' => $research->agency_id,
            'result_type' => $resultType,
            'status' => $status,
            'processing_status' => $status,
            'confidence_score' => null,
            'generated_at' => null,
            'reviewed_at' => null,
            'reviewed_by' => null,
            'processing_errors' => $processingErrors,
            'message' => $message,
        ];
    }

    private function fileForPipelineFallback(Research $research, ?int $fileId): ?ResearchFile
    {
        if ($fileId === null) {
            return null;
        }

        return $research->files()
            ->whereKey($fileId)
            ->first(['id', 'research_id', 'agency_id', 'metadata']);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function pipelineStatusEntry(mixed $metadata, string $pipeline): ?array
    {
        if (! is_array($metadata)) {
            return null;
        }

        $aiProcessing = $metadata['ai_processing'] ?? null;

        if (is_string($aiProcessing)) {
            return ['status' => $aiProcessing];
        }

        if (! is_array($aiProcessing)) {
            return null;
        }

        $entry = $aiProcessing[$pipeline] ?? null;

        if (is_string($entry)) {
            return ['status' => $entry];
        }

        if (is_array($entry)) {
            return $entry;
        }

        return ['status' => 'queued'];
    }

    private function normalizePipelineStatus(mixed $status): string
    {
        $status = is_string($status) ? trim($status) : '';

        return $status !== '' ? $status : 'queued';
    }

    private function pipelineStatusMessage(string $pipeline, string $status, mixed $storedMessage = null): string
    {
        if (is_string($storedMessage) && trim($storedMessage) !== '') {
            return trim($storedMessage);
        }

        $label = match ($pipeline) {
            'pdf_parsing' => 'PDF parsing',
            'ai_metadata' => 'AI metadata extraction',
            'sdg_classification' => 'SDG classification',
            default => 'AI processing',
        };

        return match ($status) {
            'queued' => "{$label} is queued.",
            'processing' => "{$label} is still processing.",
            'skipped' => "{$label} is unavailable in this environment.",
            'failed' => "{$label} failed.",
            'completed' => "{$label} completed, but detailed results are not available yet.",
            default => "{$label} is not available yet.",
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyPayload(Research $research, string $resultType, ?int $fileId = null): array
    {
        return [
            'research_id' => $research->id,
            'file_id' => $fileId,
            'agency_id' => $research->agency_id,
            'result_type' => $resultType,
            'status' => 'not_available',
            'confidence_score' => null,
            'generated_at' => null,
            'reviewed_at' => null,
            'reviewed_by' => null,
            'message' => 'No AI/PDF/SDG result is available for this research record yet.',
        ];
    }

    private function dateToIso(mixed $value): ?string
    {
        return $value?->toISOString();
    }
}
