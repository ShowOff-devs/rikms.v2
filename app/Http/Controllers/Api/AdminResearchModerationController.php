<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\AuthoritativeMainPdfException;
use App\Exceptions\ResearchModerationTransitionException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApproveResearchRequest;
use App\Http\Requests\Admin\ArchiveResearchRequest;
use App\Http\Requests\Admin\PublishResearchRequest;
use App\Http\Requests\Admin\RejectResearchRequest;
use App\Http\Requests\Admin\RestoreResearchRequest;
use App\Http\Requests\Admin\ReturnResearchRequest;
use App\Http\Resources\ResearchResource;
use App\Models\AuditLog;
use App\Models\Research;
use App\Models\ResearchApproval;
use App\Models\ResearchFile;
use App\Services\AuthoritativeMainPdfSelector;
use App\Services\ResearchDuplicateInvestigations;
use App\Services\ResearchModerationHistory;
use App\Services\ResearchModerationTransitionService;
use App\Services\ResearchVersionTimeline;
use App\Support\ApiResponse;
use App\Support\Statuses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminResearchModerationController extends Controller
{
    private const DUPLICATE_STATUSES = [
        Statuses::RESEARCH_SUBMITTED,
        Statuses::RESEARCH_UNDER_REVIEW,
        'approved',
        'rejected',
        Statuses::RESEARCH_PUBLISHED,
    ];

    public function __construct(private readonly ResearchModerationTransitionService $transitions) {}

    public function approve(ApproveResearchRequest $request, Research $research): JsonResponse
    {
        return $this->transitionResponse($request, $research, ResearchModerationTransitionService::APPROVE, 'Research approved.');
    }

    public function reject(RejectResearchRequest $request, Research $research): JsonResponse
    {
        return $this->transitionResponse($request, $research, ResearchModerationTransitionService::REJECT, 'Research revision requested.');
    }

    public function approveAndPublish(ApproveResearchRequest $request, Research $research): JsonResponse
    {
        return $this->transitionResponse($request, $research, ResearchModerationTransitionService::APPROVE_AND_PUBLISH, 'Research approved and published.');
    }

    public function publish(PublishResearchRequest $request, Research $research): JsonResponse
    {
        return $this->transitionResponse($request, $research, ResearchModerationTransitionService::PUBLISH, 'Research published.');
    }

    public function return(ReturnResearchRequest $request, Research $research): JsonResponse
    {
        return $this->transitionResponse($request, $research, ResearchModerationTransitionService::RETURN_TO_DRAFT, 'Research returned to draft.');
    }

    public function archive(ArchiveResearchRequest $request, Research $research): JsonResponse
    {
        return $this->transitionResponse($request, $research, ResearchModerationTransitionService::ARCHIVE, 'Research archived.');
    }

    public function duplicates(Request $request): JsonResponse
    {
        return $this->duplicateResponse($request);
    }

    public function researchDuplicates(Request $request, Research $research): JsonResponse
    {
        return $this->duplicateResponse($request, $research);
    }

    private function duplicateResponse(Request $request, ?Research $selected = null): JsonResponse
    {
        $validated = $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $query = Research::query()
            ->select(['id', 'agency_id', 'title', 'authors', 'publication_year', 'status', 'created_at', 'revision_parent_id'])
            ->with(['agency'])
            ->when($request->user()->adminAccessScope() === 'agency', fn ($query) => $query->where('agency_id', $request->user()->agency_id))
            ->whereIn('status', self::DUPLICATE_STATUSES);

        $handledPairKeys = AuditLog::query()
            ->whereIn('event', ['research.duplicate.dismissed', 'research.duplicate.flagged'])
            ->cursor()
            ->map(fn (AuditLog $log): ?string => $log->metadata['pair_key'] ?? null)
            ->filter()
            ->values()
            ->all();

        $matches = match (true) {
            $selected === null => $this->detectDuplicateMatches($query->orderBy('id')->get(), $handledPairKeys),
            in_array($selected->status, self::DUPLICATE_STATUSES, true) => $this->detectRecordDuplicates(
                $selected->loadMissing('agency'),
                $query->whereKeyNot($selected->id)->lazyById(),
                $handledPairKeys,
            ),
            default => [],
        };
        usort($matches, fn (array $left, array $right): int => $right['similarityScore'] <=> $left['similarityScore']);

        $perPage = $selected ? 5 : 20;
        $total = count($matches);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min((int) ($validated['page'] ?? 1), $lastPage);
        $visible = array_slice($matches, ($page - 1) * $perPage, $perPage);
        $abstracts = Research::query()->whereIn('id', collect($visible)
            ->flatMap(fn (array $pair): array => [$pair['original_research_id'], $pair['matching_research_id']])
            ->unique()->all())->pluck('abstract', 'id');

        foreach ($visible as &$pair) {
            $pair['originalAbstract'] = $abstracts->get($pair['original_research_id']);
            $pair['matchingAbstract'] = $abstracts->get($pair['matching_research_id']);
        }

        return ApiResponse::success('Duplicate research matches retrieved.', $visible, [
            'pagination' => ['current_page' => $page, 'last_page' => $lastPage, 'total' => $total],
        ]);
    }

    public function evidence(Request $request, Research $research, AuthoritativeMainPdfSelector $selector, ResearchVersionTimeline $timeline, ResearchModerationHistory $history, ResearchDuplicateInvestigations $investigations): JsonResponse
    {
        $document = null;
        $documentIssue = null;

        try {
            $file = $selector->selectForReview($research);
            if (Storage::disk($file->disk)->exists($file->path)) {
                $document = [
                    'id' => $file->id,
                    'name' => $file->original_name,
                    'checksum' => $file->checksum,
                    'uploaded_at' => $file->uploaded_at?->toISOString(),
                    'uploader' => $file->uploader?->name,
                ];
            } else {
                $documentIssue = 'The stored main PDF could not be found.';
            }
        } catch (AuthoritativeMainPdfException $exception) {
            $documentIssue = $exception->getMessage();
        }

        $versionTimeline = $timeline->forResearch($research);

        return ApiResponse::success('Moderation evidence retrieved.', [
            'document' => $document,
            'document_issue' => $documentIssue,
            'publication_block' => $investigations->publicationBlock($research),
            'metadata' => $research->only(['title', 'status', 'abstract', 'authors', 'publication_year', 'category', 'keywords', 'access_level', 'document_type', 'revision_number']),
            'version_timeline' => $versionTimeline,
            'decisions' => $history->forVersions($research, $versionTimeline['versions'], $request->user()),
        ]);
    }

    public function document(Research $research, int $fileId, AuthoritativeMainPdfSelector $selector): StreamedResponse
    {
        try {
            $file = $selector->selectForReview($research);
        } catch (AuthoritativeMainPdfException) {
            abort(404, 'The authoritative research PDF is unavailable.');
        }

        abort_unless((int) $file->id === $fileId, 404);

        return $this->streamDocument($file);
    }

    public function versionDocument(Research $research, AuthoritativeMainPdfSelector $selector): StreamedResponse
    {
        try {
            $file = $selector->selectForReview($research);
        } catch (AuthoritativeMainPdfException) {
            abort(404, 'No retained main PDF is available for this version.');
        }

        return $this->streamDocument($file);
    }

    private function streamDocument(ResearchFile $file): StreamedResponse
    {
        $disk = Storage::disk($file->disk);
        abort_unless($disk->exists($file->path), 404);

        return $disk->response($file->path, $file->original_name, [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function dismissDuplicate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'original_research_id' => ['required', 'integer', 'exists:research,id'],
            'matching_research_id' => ['required', 'integer', 'different:original_research_id', 'exists:research,id'],
        ]);

        $pairKey = DB::transaction(function () use ($request, $validated): string {
            $records = Research::query()
                ->whereIn('id', collect([$validated['original_research_id'], $validated['matching_research_id']])->sort()->values())
                ->when($request->user()->adminAccessScope() === 'agency', fn ($query) => $query->where('agency_id', $request->user()->agency_id))
                ->whereIn('status', self::DUPLICATE_STATUSES)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $originalResearch = $records->get($validated['original_research_id']);
            $matchingResearch = $records->get($validated['matching_research_id']);

            abort_unless($originalResearch && $matchingResearch, 422, 'Both research records must be eligible for duplicate review.');
            abort_if($this->isRevisionPair($originalResearch, $matchingResearch), 422, 'Revisions of the same research record cannot be dismissed as duplicates.');
            abort_if($this->duplicateScore($originalResearch, $matchingResearch) < 85, 422, 'These records do not meet the duplicate-alert threshold.');

            $pairKey = $this->duplicatePairKey((int) $validated['original_research_id'], (int) $validated['matching_research_id']);
            $alreadyHandled = AuditLog::query()
                ->whereIn('event', ['research.duplicate.dismissed', 'research.duplicate.flagged'])
                ->where('metadata->pair_key', $pairKey)
                ->exists();

            abort_if($alreadyHandled, 409, 'This duplicate match has already been reviewed.');

            AuditLog::query()->create([
                'user_id' => $request->user()?->id,
                'agency_id' => $request->user()?->agency_id,
                'event' => 'research.duplicate.dismissed',
                'auditable_type' => $matchingResearch->getMorphClass(),
                'auditable_id' => $matchingResearch->id,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'metadata' => [
                    'pair_key' => $pairKey,
                    'original_research_id' => (int) $validated['original_research_id'],
                    'matching_research_id' => (int) $validated['matching_research_id'],
                ],
                'created_at' => now(),
            ]);

            return $pairKey;
        });

        return ApiResponse::success('Duplicate match dismissed.', [
            'pair_key' => $pairKey,
        ]);
    }

    public function flagDuplicate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'original_research_id' => ['required', 'integer', 'exists:research,id'],
            'matching_research_id' => ['required', 'integer', 'different:original_research_id', 'exists:research,id'],
            'notes' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $result = DB::transaction(function () use ($request, $validated): array {
            $records = Research::query()
                ->whereIn('id', collect([$validated['original_research_id'], $validated['matching_research_id']])->sort()->values())
                ->when($request->user()->adminAccessScope() === 'agency', fn ($query) => $query->where('agency_id', $request->user()->agency_id))
                ->whereIn('status', self::DUPLICATE_STATUSES)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $originalResearch = $records->get($validated['original_research_id']);
            $matchingResearch = $records->get($validated['matching_research_id']);

            abort_unless($originalResearch && $matchingResearch, 422, 'Both research records must be eligible for duplicate review.');
            abort_if($this->isRevisionPair($originalResearch, $matchingResearch), 422, 'Revisions of the same research record cannot be flagged as duplicates.');

            $score = $this->duplicateScore($originalResearch, $matchingResearch);
            abort_if($score < 85, 422, 'These records do not meet the duplicate-alert threshold.');
            [, $canonicalMatch] = $this->orderedDuplicatePair($originalResearch, $matchingResearch);
            abort_unless($canonicalMatch->is($matchingResearch), 409, 'The matching record changed. Reload the duplicate alert before flagging it.');

            $pairKey = $this->duplicatePairKey((int) $validated['original_research_id'], (int) $validated['matching_research_id']);
            $alreadyHandled = AuditLog::query()
                ->whereIn('event', ['research.duplicate.dismissed', 'research.duplicate.flagged'])
                ->where('metadata->pair_key', $pairKey)
                ->exists();

            abort_if($alreadyHandled, 409, 'This duplicate match has already been reviewed.');

            $decision = ResearchApproval::query()->create([
                'research_id' => $matchingResearch->id,
                'reviewed_by' => $request->user()->id,
                'status' => 'flagged',
                'issue_type' => 'possible_duplicate',
                'remarks' => 'This record is being reviewed for a possible duplicate.',
                'reviewed_at' => now(),
            ]);

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'agency_id' => $request->user()->agency_id,
                'event' => 'research.duplicate.flagged',
                'auditable_type' => $matchingResearch->getMorphClass(),
                'auditable_id' => $matchingResearch->id,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'metadata' => [
                    'pair_key' => $pairKey,
                    'original_research_id' => (int) $validated['original_research_id'],
                    'matching_research_id' => (int) $validated['matching_research_id'],
                    'similarity_score' => $score,
                    'decision_id' => $decision->id,
                    'issue_type' => 'possible_duplicate',
                    'notes' => $validated['notes'],
                ],
                'created_at' => now(),
            ]);

            return [
                'pair_key' => $pairKey,
                'matching_research_id' => $matchingResearch->id,
            ];
        });

        return ApiResponse::success('Duplicate match flagged for review.', $result);
    }

    public function duplicateInvestigations(Request $request, ResearchDuplicateInvestigations $investigations): JsonResponse
    {
        $validated = $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $open = $investigations->latest()->filter(fn (AuditLog $log): bool => $log->event === ResearchDuplicateInvestigations::FLAGGED);
        $ids = $open->flatMap(fn (AuditLog $log): array => [$log->auditable_id, $log->metadata['original_research_id'] ?? null])->filter()->unique();
        $records = Research::withTrashed()->with('agency')
            ->when($request->user()->adminAccessScope() === 'agency', fn ($query) => $query->where('agency_id', $request->user()->agency_id))
            ->whereKey($ids->all())->get()->keyBy('id');
        $open = $open->filter(fn (AuditLog $log): bool => $records->has($log->auditable_id)
            && $records->has($log->metadata['original_research_id'] ?? null))->sortByDesc('id')->values();
        $lastPage = max(1, (int) ceil($open->count() / 10));
        $page = min((int) ($validated['page'] ?? 1), $lastPage);

        return ApiResponse::success('Open duplicate investigations retrieved.', $open->forPage($page, 10)->values()
            ->map(function (AuditLog $log) use ($records): array {
                $original = $records->get($log->metadata['original_research_id']);
                $matching = $records->get($log->auditable_id);

                return [
                    'id' => $log->id,
                    'opened_at' => $log->created_at?->toISOString(),
                    'notes' => $log->metadata['notes'] ?? null,
                    'match' => [
                        ...$this->duplicatePayload($original, $matching, $log->metadata['pair_key'], $this->duplicateSignals($original, $matching)),
                        'originalAbstract' => $original->abstract,
                        'matchingAbstract' => $matching->abstract,
                    ],
                ];
            }), ['pagination' => ['current_page' => $page, 'last_page' => $lastPage, 'total' => $open->count()]]);
    }

    public function resolveDuplicateInvestigation(Request $request, AuditLog $flag, ResearchDuplicateInvestigations $investigations): JsonResponse
    {
        abort_unless($flag->event === ResearchDuplicateInvestigations::FLAGGED && $flag->auditable_type === (new Research)->getMorphClass(), 404);
        $validated = $request->validate([
            'outcome' => ['required', 'in:not_duplicate,confirmed_duplicate'],
            'notes' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        DB::transaction(function () use ($request, $flag, $validated, $investigations): void {
            $originalId = (int) ($flag->metadata['original_research_id'] ?? 0);
            $matchingId = (int) $flag->auditable_id;
            $records = Research::withTrashed()->whereKey([$originalId, $matchingId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($records->count() === 2 && $records->every(fn (Research $record): bool => $request->user()->canAccessAgency((int) $record->agency_id)), 403);

            $pairKey = $flag->metadata['pair_key'] ?? null;
            $latest = $investigations->latest($records->get($matchingId))->get($pairKey);
            abort_unless($latest?->id === $flag->id, 409, 'This investigation has already been resolved.');

            ResearchApproval::query()->whereKey($flag->metadata['decision_id'] ?? 0)
                ->where('research_id', $matchingId)->where('status', 'flagged')->update(['closed_at' => now()]);
            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'agency_id' => $records->get($matchingId)->agency_id,
                'event' => ResearchDuplicateInvestigations::RESOLVED,
                'auditable_type' => $flag->auditable_type,
                'auditable_id' => $matchingId,
                'metadata' => [
                    ...$validated,
                    'pair_key' => $pairKey,
                    'original_research_id' => $originalId,
                    'matching_research_id' => $matchingId,
                    'flag_audit_id' => $flag->id,
                ],
                'created_at' => now(),
            ]);
        }, 3);

        return ApiResponse::success('Duplicate investigation resolved.');
    }

    public function activity(Request $request): JsonResponse
    {
        $logs = AuditLog::query()
            ->with(['user', 'auditable'])
            ->whereIn('event', array_keys(ResearchModerationHistory::ACTIONS))
            ->when($request->user()->adminAccessScope() === 'agency', fn ($query) => $query->where('agency_id', $request->user()->agency_id))
            ->latest('created_at')
            ->limit(50)
            ->get()
            ->map(fn (AuditLog $log): array => $this->moderationActivityPayload($log))
            ->values();

        return ApiResponse::success('Moderation activity retrieved.', $logs);
    }

    public function restore(RestoreResearchRequest $request, Research $research): JsonResponse
    {
        return $this->transitionResponse($request, $research, ResearchModerationTransitionService::RESTORE, 'Research restored.');
    }

    private function transitionResponse(Request $request, Research $research, string $action, string $message): JsonResponse
    {
        abort_unless($request->user()->canAccessAgency((int) $research->agency_id), 403);

        try {
            $updatedResearch = $this->transitions->transition($request, $research, $action);
        } catch (ResearchModerationTransitionException $exception) {
            return ApiResponse::error($exception->getMessage(), [
                'research' => [$exception->getMessage()],
                'code' => [$exception->stale ? 'RESEARCH_MODERATION_CONFLICT' : 'RESEARCH_MODERATION_TRANSITION_INVALID'],
                'current_status' => [$exception->currentStatus],
                'refresh_url' => ["/api/admin/research/{$research->id}"],
            ], $exception->statusCode());
        }

        return ApiResponse::success(
            $message,
            (new ResearchResource($updatedResearch->load(['agency', 'uploader', 'latestModerationDecision.reviewer'])))->resolve($request),
        );
    }

    /**
     * @param  iterable<int, Research>  $records
     * @param  array<int, string>  $handledPairKeys
     * @return array<int, array<string, mixed>>
     */
    private function detectDuplicateMatches(iterable $records, array $handledPairKeys): array
    {
        $matches = [];
        $handled = array_flip($handledPairKeys);

        $index = [];

        foreach ($records as $left) {
            $title = $this->normalizedText((string) $left->title);
            $length = mb_strlen($title);
            if ($length === 0) {
                continue;
            }

            $characters = array_count_values(mb_str_split($title));
            // Matching characters must cover at least 82.5% of the mean title
            // length, even with both metadata bonuses and score rounding.
            for ($size = (int) ceil($length * 33 / 47); $size <= (int) floor($length * 47 / 33); $size++) {
                foreach ($index[$size] ?? [] as [$right, $otherCharacters]) {
                    if (! $this->couldMatch($characters, $otherCharacters, $length + $size)) {
                        continue;
                    }

                    $match = $this->duplicateMatch($left, $right, $handled);
                    if ($match !== null) {
                        $matches[] = $match;
                    }
                }
            }
            $index[$length][] = [$left, $characters];
        }

        return $matches;
    }

    private function detectRecordDuplicates(Research $selected, iterable $candidates, array $handledPairKeys): array
    {
        $title = $this->normalizedText((string) $selected->title);
        $characters = array_count_values(mb_str_split($title));
        $handled = array_flip($handledPairKeys);
        $matches = [];

        foreach ($candidates as $candidate) {
            $otherTitle = $this->normalizedText((string) $candidate->title);
            if (! $this->couldMatch($characters, array_count_values(mb_str_split($otherTitle)), mb_strlen($title) + mb_strlen($otherTitle))) {
                continue;
            }

            $match = $this->duplicateMatch($selected, $candidate, $handled);
            if ($match !== null) {
                $matches[] = $match;
            }
        }

        return $matches;
    }

    private function couldMatch(array $leftCharacters, array $rightCharacters, int $combinedLength): bool
    {
        $overlap = 0;
        foreach ($leftCharacters as $character => $count) {
            $overlap += min($count, $rightCharacters[$character] ?? 0);
        }

        return $combinedLength > 0 && 160 * $overlap >= 66 * $combinedLength;
    }

    private function duplicateMatch(Research $left, Research $right, array $handled): ?array
    {
        $pairKey = $this->duplicatePairKey((int) $left->id, (int) $right->id);
        if (isset($handled[$pairKey]) || $this->isRevisionPair($left, $right)) {
            return null;
        }

        $signals = $this->duplicateSignals($left, $right);
        if ($signals['score'] < 85) {
            return null;
        }

        [$original, $matching] = $this->orderedDuplicatePair($left, $right);

        return $this->duplicatePayload($original, $matching, $pairKey, $signals);
    }

    private function duplicatePayload(Research $original, Research $matching, string $pairKey, array $signals): array
    {
        return [
            'id' => $pairKey,
            'original_research_id' => $original->id,
            'matching_research_id' => $matching->id,
            'originalTitle' => $original->title,
            'matchingTitle' => $matching->title,
            'originalAgency' => $original->agency?->short_name ?? $original->agency?->name ?? 'Agency',
            'matchingAgency' => $matching->agency?->short_name ?? $matching->agency?->name ?? 'Agency',
            'originalStatus' => $original->status,
            'matchingStatus' => $matching->status,
            'similarityScore' => $signals['score'],
            'detectedAt' => ($matching->created_at ?? now())->toISOString(),
            'originalAuthors' => $original->authors ?? [],
            'matchingAuthors' => $matching->authors ?? [],
            'originalYear' => $original->publication_year,
            'matchingYear' => $matching->publication_year,
            'matchReason' => $signals['exactTitle'] ? 'Exact normalized title match.' : 'Similar normalized titles.',
            'signals' => $signals,
        ];
    }

    private function duplicateScore(Research $left, Research $right): int
    {
        return $this->duplicateSignals($left, $right)['score'];
    }

    private function duplicateSignals(Research $left, Research $right): array
    {
        // similar_text can return different scores when the arguments are swapped.
        if ($left->id > $right->id) {
            [$left, $right] = [$right, $left];
        }

        $leftTitle = $this->normalizedText((string) $left->title);
        $rightTitle = $this->normalizedText((string) $right->title);

        $hasTitles = $leftTitle !== '' && $rightTitle !== '';
        $titleSimilarity = 0.0;
        if ($hasTitles) {
            $titleSimilarity = $this->titleSimilarity($leftTitle, $rightTitle);
        }

        $titlePoints = (int) round($titleSimilarity * 0.9);
        $sameYear = (bool) $left->publication_year && $left->publication_year === $right->publication_year;
        $sharedAuthors = $this->normalizedAuthors($left)->intersect($this->normalizedAuthors($right))->unique()->values()->all();

        return [
            'score' => $hasTitles ? $titlePoints + ($sameYear ? 5 : 0) + ($sharedAuthors !== [] ? 5 : 0) : 0,
            'titleSimilarity' => round($titleSimilarity, 1),
            'titlePoints' => $titlePoints,
            'exactTitle' => $hasTitles && $leftTitle === $rightTitle,
            'sameYear' => $sameYear,
            'sharedAuthorKeys' => $sharedAuthors,
        ];
    }

    private function normalizedAuthors(Research $research): Collection
    {
        return collect($research->authors ?? [])
            ->filter(fn ($author): bool => is_string($author))
            ->map(fn (string $author): string => $this->normalizedText($author))
            ->filter();
    }

    private function normalizedText(string $value): string
    {
        $value = class_exists(\Normalizer::class) ? (\Normalizer::normalize($value) ?: $value) : $value;

        return trim((string) preg_replace('/[^\p{L}\p{N}\p{M}]+/u', ' ', mb_strtolower($value)));
    }

    private function titleSimilarity(string $left, string $right): float
    {
        if ($left === $right) {
            return 100;
        }

        // Keep established ASCII scores and compare other scripts by code point.
        if (strlen($left) === mb_strlen($left) && strlen($right) === mb_strlen($right)) {
            similar_text($left, $right, $similarity);

            return $similarity;
        }

        $leftCharacters = mb_str_split($left);
        $rightCharacters = mb_str_split($right);
        $previous = array_fill(0, count($rightCharacters) + 1, 0);
        foreach ($leftCharacters as $leftCharacter) {
            $current = [0];
            foreach ($rightCharacters as $index => $rightCharacter) {
                $current[] = $leftCharacter === $rightCharacter
                    ? $previous[$index] + 1
                    : max($previous[$index + 1], $current[$index]);
            }
            $previous = $current;
        }

        return 200 * $previous[count($rightCharacters)] / (count($leftCharacters) + count($rightCharacters));
    }

    private function isRevisionPair(Research $left, Research $right): bool
    {
        return (int) $left->revision_parent_id === (int) $right->id
            || (int) $right->revision_parent_id === (int) $left->id
            || ($left->revision_parent_id !== null && (int) $left->revision_parent_id === (int) $right->revision_parent_id);
    }

    /**
     * @return array{0: Research, 1: Research}
     */
    private function orderedDuplicatePair(Research $left, Research $right): array
    {
        if ($left->status === Statuses::RESEARCH_PUBLISHED && $right->status !== Statuses::RESEARCH_PUBLISHED) {
            return [$left, $right];
        }

        if ($right->status === Statuses::RESEARCH_PUBLISHED && $left->status !== Statuses::RESEARCH_PUBLISHED) {
            return [$right, $left];
        }

        return [$left->created_at, $left->id] <= [$right->created_at, $right->id]
            ? [$left, $right]
            : [$right, $left];
    }

    private function duplicatePairKey(int $leftId, int $rightId): string
    {
        return min($leftId, $rightId).':'.max($leftId, $rightId);
    }

    /**
     * @return array<string, mixed>
     */
    private function moderationActivityPayload(AuditLog $log): array
    {
        $research = $log->auditable instanceof Research ? $log->auditable : null;

        return [
            'id' => (string) $log->id,
            'actor' => $log->user?->name ?? 'System',
            'action' => $this->moderationActivityAction($log->event),
            'researchTitle' => $research?->title ?? 'Research record',
            'timestamp' => ($log->created_at ?? now())->toISOString(),
            'type' => $this->moderationActivityType($log->event),
        ];
    }

    private function moderationActivityAction(string $event): string
    {
        return match ($event) {
            'research.approved' => 'Approved research:',
            'research.approved_published' => 'Approved and published research:',
            'research.rejected' => 'Flagged for revision:',
            'research.published' => 'Published research:',
            'research.returned' => 'Returned research to draft:',
            'research.archived' => 'Archived research:',
            'research.restored' => 'Restored research:',
            'research.superseded' => 'Superseded previous version:',
            'research.duplicate.dismissed' => 'Marked not duplicate:',
            'research.duplicate.flagged' => 'Flagged duplicate for review:',
            'research.duplicate.resolved' => 'Resolved duplicate investigation:',
            default => 'Updated moderation status:',
        };
    }

    private function moderationActivityType(string $event): string
    {
        return match ($event) {
            'research.approved' => 'approved',
            'research.approved_published' => 'version-approved',
            'research.rejected', 'research.returned' => 'revision-requested',
            'research.published', 'research.superseded' => 'version-approved',
            'research.archived' => 'archived',
            'research.duplicate.dismissed', 'research.duplicate.resolved' => 'duplicate-resolved',
            'research.duplicate.flagged' => 'revision-requested',
            default => 'issue-resolved',
        };
    }
}
