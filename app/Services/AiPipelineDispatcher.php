<?php

namespace App\Services;

use App\Exceptions\AuthoritativeMainPdfException;
use App\Jobs\ClassifyResearchSdgJob;
use App\Jobs\ExtractResearchMetadataJob;
use App\Jobs\ParsePdfDocumentJob;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Services\Reports\PARAiMetadataAvailability;
use App\Support\DocumentTypes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AiPipelineDispatcher
{
    private const JOBS = [ParsePdfDocumentJob::class, ExtractResearchMetadataJob::class, ClassifyResearchSdgJob::class];

    public function __construct(
        private readonly AuthoritativeMainPdfSelector $mainPdf,
        private readonly AiPipelineRunManager $runs,
        private readonly RequiredAuditWriter $audit,
        private readonly PARAiMetadataAvailability $metadataAvailability,
    ) {}

    public function dispatch(ResearchFile $file): void
    {
        if ($file->file_type === DocumentTypes::PROJECT_ACCOMPLISHMENT) {
            throw new \LogicException('PAR AI processing requires a tracked dispatch.');
        }

        $agencyId = $file->agency_id === null ? null : (int) $file->agency_id;
        $uploadedByUserId = $file->uploaded_by === null ? null : (int) $file->uploaded_by;

        Bus::chain([
            new ParsePdfDocumentJob((int) $file->research_id, (int) $file->id, $agencyId, $uploadedByUserId),
            new ExtractResearchMetadataJob((int) $file->research_id, (int) $file->id, $agencyId, $uploadedByUserId),
            new ClassifyResearchSdgJob((int) $file->research_id, (int) $file->id, $agencyId, $uploadedByUserId),
        ])->dispatch();

    }

    public function startPAR(int $researchId, Request $request, ?int $expectedFileId = null, bool $allowRetry = true): array
    {
        $missingResult = $allowRetry ? $this->confirmedMissingResult($researchId, $request, $expectedFileId) : null;

        return DB::transaction(function () use ($researchId, $request, $expectedFileId, $allowRetry, $missingResult): array {
            $research = Research::query()->lockForUpdate()->findOrFail($researchId);
            $actor = $request->user();
            $this->authorizePARDispatch($research, $request, $expectedFileId);

            $file = $this->mainPdf->select($research, $actor?->agency_id, true);
            if ($file->file_type !== DocumentTypes::PROJECT_ACCOMPLISHMENT
                || ($expectedFileId !== null && $expectedFileId !== (int) $file->id)
                || ! preg_match('/^[a-f0-9]{64}$/i', (string) $file->checksum)) {
                throw new AuthoritativeMainPdfException('STALE_MAIN_PDF', 'The authoritative PAR PDF has changed or cannot be verified.');
            }

            $run = $this->reconcileLocked($file);
            $retryMissing = $missingResult !== null && $missingResult === $run;
            if ($run && $run['id'] === $this->runs->runId($research, $file)
                && (in_array($run['status'], ['queued', 'processing'], true)
                    || ($run['status'] === 'completed' && ! $retryMissing)
                    || ! $allowRetry)) {
                return ['run' => $run, 'reused' => true];
            }

            $attempt = (string) Str::uuid();
            $run = $this->runs->queuedRun($research, $file, (int) ($actor?->id ?? $file->uploaded_by));
            $run['attempt_id'] = $attempt;
            $run['attempt_number'] = 1 + (int) data_get($this->runs->run($file), 'attempt_number', 0);
            $queue = (string) config('queue.default');
            $atomicQueue = $this->usesLocalDatabaseQueue($queue);
            $run['queue_connection'] = $queue;
            $this->runs->saveRun($file, $run);
            $this->audit->record($request, 'ai_processing.queued', $research, null, null, [
                'processing_id' => $run['id'], 'attempt' => $run['attempt_number'], 'file_id' => $file->id,
            ]);

            try {
                if (! $atomicQueue) {
                    throw new \RuntimeException('The PAR AI database queue is unavailable.');
                }

                $jobs = array_map(function (string $job) use ($research, $file, $attempt) {
                    $stage = new $job((int) $research->id, (int) $file->id, (int) $research->agency_id, $file->uploaded_by, $file->checksum);
                    $stage->attemptId = $attempt;

                    return $stage;
                }, self::JOBS);
                $jobs[0]->beforeCommit();
                Bus::chain($jobs)->onConnection($queue)->onQueue(AiPipelineRunManager::QUEUE)->dispatch();
            } catch (Throwable $exception) {
                $run['status'] = 'failed';
                $run['failed_at'] = $run['updated_at'] = now()->toISOString();
                $run['stages']['pdf_parsing'] = ['status' => 'failed', 'reason' => 'AI processing could not be queued.', 'updated_at' => $run['updated_at']];
                $this->runs->saveRun($file, $run);
                $this->audit->record($request, 'ai_processing.dispatch_failed', $research, null, null, [
                    'processing_id' => $run['id'], 'attempt' => $run['attempt_number'], 'file_id' => $file->id,
                ]);
                Log::warning('PAR AI dispatch unavailable.', ['research_id' => $research->id, 'file_id' => $file->id, 'exception' => $exception::class]);
            }

            return ['run' => $run, 'reused' => false];
        }, 3);
    }

    private function confirmedMissingResult(int $researchId, Request $request, ?int $expectedFileId): ?array
    {
        $research = Research::query()->findOrFail($researchId);
        $this->authorizePARDispatch($research, $request, $expectedFileId);
        $file = $this->mainPdf->select($research, $request->user()?->agency_id);
        $run = $this->runs->run($file);

        // Probe MongoDB outside the SQL lock. The transaction checks that the same completed run still owns the file.
        return $file->file_type === DocumentTypes::PROJECT_ACCOMPLISHMENT
            && ($expectedFileId === null || $expectedFileId === (int) $file->id)
            && ($run['status'] ?? null) === 'completed'
            && ($run['id'] ?? null) === $this->runs->runId($research, $file)
            && $this->metadataAvailability->forFile($file) === 'missing'
                ? $run
                : null;
    }

    private function authorizePARDispatch(Research $research, Request $request, ?int $expectedFileId): void
    {
        $actor = $request->user();
        if (($actor && (! $actor->isActive() || ! $actor->can('updateAgencyDraft', $research)))
            || (! $actor && ($expectedFileId === null || ! app()->runningInConsole()))) {
            throw new AuthorizationException;
        }
    }

    public function reconcilePAR(ResearchFile $file): ?array
    {
        return DB::transaction(function () use ($file): ?array {
            $locked = ResearchFile::query()->whereKey($file->id)->lockForUpdate()->first();

            return $locked ? $this->reconcileLocked($locked) : null;
        });
    }

    private function reconcileLocked(ResearchFile $file): ?array
    {
        $run = $this->runs->run($file);
        if (! $run || ! in_array($run['status'], ['queued', 'processing'], true)) {
            return $run;
        }

        $queue = (string) ($run['queue_connection'] ?? config('queue.default'));
        $retryAfter = (int) config("queue.connections.{$queue}.retry_after", 180);
        $grace = max(300, $retryAfter + 120, (int) config('rikms.ai_processing.stalled_after_seconds', 1800));
        if (! $this->usesLocalDatabaseQueue($queue) || Carbon::parse($run['updated_at'])->gte(now()->subSeconds($grace))) {
            return $run;
        }

        // Legacy tracked chains do not have a marker. Wait until their queue drains.
        $jobs = DB::table(config("queue.connections.{$queue}.table", 'jobs'))->where('queue', AiPipelineRunManager::QUEUE);
        if (isset($run['attempt_id'])) {
            $jobs->whereIn('payload->displayName', array_map(
                fn (string $job): string => $job::queueDisplayName($job, $run['attempt_id']),
                self::JOBS,
            ));
        }
        if ($jobs->exists()) {
            return $run;
        }

        $run['status'] = 'stalled';
        $run['updated_at'] = now()->toISOString();
        $this->runs->saveRun($file, $run);
        Log::notice('PAR AI attempt stalled after its queue job disappeared.', ['file_id' => $file->id, 'attempt' => $run['attempt_number'] ?? null]);

        return $run;
    }

    private function usesLocalDatabaseQueue(string $queue): bool
    {
        return config("queue.connections.{$queue}.driver") === 'database'
            && (int) config("queue.connections.{$queue}.retry_after", 180) > 120
            && (config("queue.connections.{$queue}.connection") ?? config('database.default')) === config('database.default');
    }
}
