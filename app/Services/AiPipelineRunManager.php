<?php

namespace App\Services;

use App\Exceptions\PermanentAiPipelineException;
use App\Models\Research;
use App\Models\ResearchFile;
use Illuminate\Support\Facades\DB;

class AiPipelineRunManager
{
    public const QUEUE = 'ai-processing';

    public const STAGES = ['pdf_parsing', 'ai_metadata', 'sdg_classification'];

    public function __construct(private readonly AuthoritativeMainPdfSelector $mainPdfSelector) {}

    public function runId(Research $research, ResearchFile $file): string
    {
        return hash('sha256', implode('|', [
            'ai-pipeline-v1',
            $research->id,
            $file->id,
            strtolower((string) $file->checksum),
        ]));
    }

    /** @return array<string, mixed> */
    public function queuedRun(Research $research, ResearchFile $file, int $requestedBy): array
    {
        $now = now()->toISOString();

        return [
            'id' => $this->runId($research, $file),
            'research_id' => (int) $research->id,
            'file_id' => (int) $file->id,
            'file_checksum' => (string) $file->checksum,
            'status' => 'queued',
            'queue' => self::QUEUE,
            'requested_by' => $requestedBy,
            'queued_at' => $now,
            'updated_at' => $now,
            'stages' => collect(self::STAGES)->mapWithKeys(fn (string $stage): array => [
                $stage => ['status' => 'queued', 'updated_at' => $now],
            ])->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    public function run(ResearchFile $file): ?array
    {
        $run = data_get($file->metadata, 'ai_processing.run');

        return is_array($run) ? $run : null;
    }

    public function saveRun(ResearchFile $file, array $run): void
    {
        $metadata = $file->metadata ?? [];
        data_set($metadata, 'ai_processing.run', $run);
        $file->forceFill(['metadata' => $metadata])->save();
    }

    /** Fence publication from displaced attempts without holding a lock during extraction. */
    public function publish(int $fileId, ?string $attempt, callable $publish, ?string $checksum = null): void
    {
        DB::transaction(function () use ($fileId, $attempt, $publish, $checksum): void {
            $file = ResearchFile::query()->whereKey($fileId)->lockForUpdate()->first();
            $run = $file ? $this->run($file) : null;
            $this->assertAttempt($run, $attempt);

            if ($attempt !== null && ($file->status !== 'active' || $file->archived_at !== null || ! hash_equals(strtolower((string) $file->checksum), strtolower((string) $checksum)))) {
                throw new PermanentAiPipelineException('stale_file');
            }

            $publish();
        });
    }

    private function assertAttempt(?array $run, ?string $attempt): void
    {
        if (($run['attempt_id'] ?? null) !== $attempt
            || ($attempt !== null && ! in_array($run['status'] ?? null, ['queued', 'processing'], true))) {
            throw new PermanentAiPipelineException('stale_attempt');
        }
    }

    public function assertCurrent(int $researchId, int $fileId, ?int $agencyId, string $checksum): ResearchFile
    {
        $research = Research::withTrashed()->find($researchId);

        if (! $research || $research->trashed()) {
            throw new PermanentAiPipelineException('stale_research');
        }

        try {
            $file = $this->mainPdfSelector->select($research, $agencyId);
        } catch (\Throwable $exception) {
            throw new PermanentAiPipelineException('stale_file');
        }

        if ((int) $file->id !== $fileId
            || ! is_string($file->checksum)
            || ! hash_equals(strtolower($file->checksum), strtolower($checksum))) {
            throw new PermanentAiPipelineException('stale_file');
        }

        return $file;
    }

    public function startStage(int $researchId, int $fileId, ?int $agencyId, string $checksum, string $stage, ?string $attempt = null): void
    {
        $this->assertStage($stage);
        $this->assertCurrent($researchId, $fileId, $agencyId, $checksum);
        $this->update($fileId, $checksum, function (array $run) use ($stage): array {
            $run['status'] = 'processing';
            $run['started_at'] ??= now()->toISOString();
            $run['stages'][$stage] = [
                'status' => 'processing',
                'updated_at' => now()->toISOString(),
            ];

            return $run;
        }, $attempt);
    }

    public function completeStage(int $fileId, string $checksum, string $stage, ?string $attempt = null): void
    {
        $this->assertStage($stage);
        $this->update($fileId, $checksum, function (array $run) use ($stage): array {
            $run['stages'][$stage] = [
                'status' => 'completed',
                'updated_at' => now()->toISOString(),
            ];

            if ($stage === 'sdg_classification') {
                $run['status'] = 'completed';
                $run['completed_at'] = now()->toISOString();
            }

            return $run;
        }, $attempt);
    }

    public function failStage(int $fileId, string $checksum, string $stage, string $reason, bool $stale = false, ?string $attempt = null): void
    {
        $this->assertStage($stage);
        $this->update($fileId, $checksum, function (array $run) use ($stage, $reason, $stale): array {
            $status = $stale ? 'stale' : 'failed';
            $run['status'] = $status;
            $run['failed_at'] = now()->toISOString();
            $run['stages'][$stage] = [
                'status' => $status,
                'reason' => str($reason)->limit(160)->toString(),
                'updated_at' => now()->toISOString(),
            ];

            return $run;
        }, $attempt);
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $callback */
    private function update(int $fileId, string $checksum, callable $callback, ?string $attempt): void
    {
        DB::transaction(function () use ($fileId, $checksum, $callback, $attempt): void {
            $file = ResearchFile::query()->whereKey($fileId)->lockForUpdate()->first();
            $run = $file ? $this->run($file) : null;

            if (! $file || ! $run || ! hash_equals(strtolower((string) ($run['file_checksum'] ?? '')), strtolower($checksum))) {
                throw new PermanentAiPipelineException('stale_run');
            }

            $this->assertAttempt($run, $attempt);
            $run = $callback($run);
            $run['updated_at'] = now()->toISOString();
            $this->saveRun($file, $run);
        }, 3);
    }

    private function assertStage(string $stage): void
    {
        if (! in_array($stage, self::STAGES, true)) {
            throw new PermanentAiPipelineException('invalid_stage');
        }
    }
}
