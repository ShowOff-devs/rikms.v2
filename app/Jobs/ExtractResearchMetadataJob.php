<?php

namespace App\Jobs;

use App\Exceptions\PermanentAiPipelineException;
use App\Jobs\Concerns\FencesAiPipelineAttempt;
use App\Models\Mongo\AiMetadata;
use App\Services\AI\OpenAiResearchMetadataExtractor;
use App\Services\AiPipelineResultWriter;
use App\Services\AiPipelineRunManager;
use App\Services\PlatformSettingsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExtractResearchMetadataJob implements ShouldQueue
{
    use FencesAiPipelineAttempt, Queueable;

    public int $timeout = 120;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60];

    public function __construct(
        public int $researchId,
        public int $fileId,
        public ?int $agencyId,
        public ?int $uploadedByUserId,
        ?string $fileChecksum = null,
    ) {
        $this->fileChecksum = $fileChecksum;
    }

    public function handle(
        AiPipelineResultWriter $writer,
        ?OpenAiResearchMetadataExtractor $extractor = null,
        ?AiPipelineRunManager $runs = null,
    ): void {
        $runs ??= app(AiPipelineRunManager::class);

        if (! $this->canStartLegacyPipeline()) {
            return;
        }

        if ($this->fileChecksum) {
            try {
                $runs->startStage($this->researchId, $this->fileId, $this->agencyId, $this->fileChecksum, 'ai_metadata', $this->attemptId);
            } catch (PermanentAiPipelineException $exception) {
                if ($this->job) {
                    $this->fail($exception);

                    return;
                }

                throw $exception;
            }
        }

        if (! app(PlatformSettingsService::class)->aiProcessingEnabled()) {
            $this->publishForAttempt(fn () => $writer->markAiProcessingSkipped($this->fileId));

            if ($this->fileChecksum) {
                throw new \RuntimeException('AI-assisted processing is disabled.');
            }

            return;
        }

        if ($this->attemptId !== null && AiMetadata::query()
            ->where('research_id', $this->researchId)->where('file_id', $this->fileId)
            ->where('agency_id', $this->agencyId)->where('file_checksum', $this->fileChecksum)
            ->where('processing_status', 'completed')->exists()) {
            $runs->completeStage($this->fileId, $this->fileChecksum, 'ai_metadata', $this->attemptId);

            return;
        }

        $extractor ??= app(OpenAiResearchMetadataExtractor::class);
        $text = null;

        try {
            $text = $writer->latestExtractedPdfText($this->researchId, $this->fileId, $this->agencyId);
        } catch (Throwable $exception) {
            Log::warning('Unable to read latest PDF parsing result for metadata extraction.', [
                'research_id' => $this->researchId,
                'file_id' => $this->fileId,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        if (! is_string($text) || trim($text) === '') {
            $this->publishForAttempt(fn () => $writer->writeAiMetadataFailure(
                $this->researchId,
                $this->fileId,
                $this->agencyId,
                $this->uploadedByUserId,
                'No extracted PDF text is available for metadata extraction.',
            ));

            $this->failPermanently('missing_pdf_text', $runs);

            return;
        }

        $metadata = $extractor->extract($text);

        $this->publishForAttempt(fn () => $writer->writeAiMetadataResult(
            $this->researchId,
            $this->fileId,
            $this->agencyId,
            $this->uploadedByUserId,
            $metadata,
            ...($this->attemptId !== null ? [true] : []),
        ));

        if ($this->fileChecksum) {
            $runs->completeStage($this->fileId, $this->fileChecksum, 'ai_metadata', $this->attemptId);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $message = $exception instanceof PermanentAiPipelineException
            ? $exception->reason
            : 'Metadata extraction exhausted its retry limit.';

        try {
            $this->publishForAttempt(fn () => app(AiPipelineResultWriter::class)->writeAiMetadataFailure(
                $this->researchId,
                $this->fileId,
                $this->agencyId,
                $this->uploadedByUserId,
                $message,
            ));
        } catch (Throwable $writeException) {
            Log::warning('Unable to persist failed AI metadata result.', [
                'research_id' => $this->researchId,
                'file_id' => $this->fileId,
                'error' => $writeException->getMessage(),
            ]);
        }

        if ($this->fileChecksum) {
            try {
                app(AiPipelineRunManager::class)->failStage(
                    $this->fileId,
                    $this->fileChecksum,
                    'ai_metadata',
                    $message,
                    $exception instanceof PermanentAiPipelineException && str_starts_with($exception->reason, 'stale'),
                    $this->attemptId,
                );
            } catch (Throwable $statusException) {
                Log::warning('Unable to persist failed AI metadata pipeline status.', [
                    'research_id' => $this->researchId,
                    'file_id' => $this->fileId,
                    'error' => $statusException->getMessage(),
                ]);
            }
        }
    }

    private function failPermanently(string $reason, AiPipelineRunManager $runs): void
    {
        if ($this->fileChecksum) {
            try {
                $runs->failStage($this->fileId, $this->fileChecksum, 'ai_metadata', $reason, false, $this->attemptId);
            } catch (Throwable) {
                // Preserve terminal queue behavior even when the run became stale concurrently.
            }
        }

        $exception = new PermanentAiPipelineException($reason);

        if ($this->job) {
            $this->fail($exception);

            return;
        }

        if ($this->fileChecksum) {
            throw $exception;
        }
    }
}
