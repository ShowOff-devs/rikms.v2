<?php

namespace App\Jobs\Concerns;

use App\Exceptions\PermanentAiPipelineException;
use App\Models\ResearchFile;
use App\Services\AiPipelineRunManager;

trait FencesAiPipelineAttempt
{
    // Older queued jobs did not serialize this field. PHP restores the property default.
    public ?string $fileChecksum = null;

    public ?string $attemptId = null;

    public function displayName(): string
    {
        return self::queueDisplayName(static::class, $this->attemptId);
    }

    public static function queueDisplayName(string $job, ?string $attempt): string
    {
        return $attempt === null ? $job : "{$job}:{$attempt}";
    }

    private function publishForAttempt(callable $publish): void
    {
        app(AiPipelineRunManager::class)->publish($this->fileId, $this->attemptId, $publish, $this->fileChecksum);
    }

    private function canStartLegacyPipeline(): bool
    {
        if ($this->fileChecksum !== null || ! data_get(ResearchFile::find($this->fileId)?->metadata, 'ai_processing.run.attempt_id')) {
            return true;
        }

        $exception = new PermanentAiPipelineException('stale_attempt');
        if (! $this->job) {
            throw $exception;
        }
        $this->fail($exception);

        return false;
    }
}
