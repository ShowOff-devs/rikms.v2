<?php

namespace App\Jobs;

use App\Exceptions\PermanentAiPipelineException;
use App\Jobs\Concerns\FencesAiPipelineAttempt;
use App\Models\Mongo\AiMetadata;
use App\Models\Mongo\PdfParsingResult;
use App\Models\Mongo\SdgClassification;
use App\Models\ResearchFile;
use App\Services\AI\OpenAiSdgClassifier;
use App\Services\AiPipelineResultWriter;
use App\Services\AiPipelineRunManager;
use App\Services\PlatformSettingsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ClassifyResearchSdgJob implements ShouldQueue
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
        ?OpenAiSdgClassifier $classifier = null,
        ?AiPipelineRunManager $runs = null,
    ): void {
        $runs ??= app(AiPipelineRunManager::class);

        if (! $this->canStartLegacyPipeline()) {
            return;
        }

        if ($this->fileChecksum) {
            try {
                $runs->startStage($this->researchId, $this->fileId, $this->agencyId, $this->fileChecksum, 'sdg_classification', $this->attemptId);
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

        if ($this->attemptId !== null && SdgClassification::query()
            ->where('research_id', $this->researchId)->where('file_id', $this->fileId)
            ->where('agency_id', $this->agencyId)->where('file_checksum', $this->fileChecksum)
            ->where('processing_status', 'completed')->exists()) {
            $runs->completeStage($this->fileId, $this->fileChecksum, 'sdg_classification', $this->attemptId);

            return;
        }

        $classifier ??= app(OpenAiSdgClassifier::class);

        try {
            $metadata = $this->latestCompletedAiMetadata();
            $pdf = $this->latestCompletedPdfParsingResult();

            if (! $metadata || ! $pdf || ! is_string($pdf->extracted_text) || trim($pdf->extracted_text) === '') {
                $this->publishForAttempt(fn () => $writer->writeSdgClassificationFailure(
                    $this->researchId,
                    $this->fileId,
                    $this->agencyId,
                    $this->uploadedByUserId,
                    'Completed AI metadata and extracted PDF text are required for SDG classification.',
                ));

                $this->failPermanently('missing_classification_prerequisites', $runs);

                return;
            }

            $result = $classifier->classify($this->classificationPayload($metadata, $pdf));

            $this->publishForAttempt(fn () => $writer->writeSdgClassificationResult(
                $this->researchId,
                $this->fileId,
                $this->agencyId,
                $this->uploadedByUserId,
                $result,
                ...($this->attemptId !== null ? [true] : []),
            ));

            if ($this->fileChecksum) {
                $runs->completeStage($this->fileId, $this->fileChecksum, 'sdg_classification', $this->attemptId);
            }
        } catch (Throwable $exception) {
            if ($exception instanceof PermanentAiPipelineException) {
                throw $exception;
            }

            Log::warning('OpenAI research SDG classification failed.', [
                'research_id' => $this->researchId,
                'file_id' => $this->fileId,
                'error' => $exception->getMessage(),
            ]);

            if ($this->fileChecksum) {
                throw $exception;
            }

            $this->publishForAttempt(fn () => $writer->writeSdgClassificationFailure(
                $this->researchId,
                $this->fileId,
                $this->agencyId,
                $this->uploadedByUserId,
                $exception->getMessage(),
            ));
        }
    }

    public function failed(?Throwable $exception): void
    {
        $message = $exception instanceof PermanentAiPipelineException
            ? $exception->reason
            : 'SDG classification exhausted its retry limit.';

        try {
            $this->publishForAttempt(fn () => app(AiPipelineResultWriter::class)->writeSdgClassificationFailure(
                $this->researchId,
                $this->fileId,
                $this->agencyId,
                $this->uploadedByUserId,
                $message,
            ));
        } catch (Throwable $writeException) {
            Log::warning('Unable to persist failed SDG classification result.', [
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
                    'sdg_classification',
                    $message,
                    $exception instanceof PermanentAiPipelineException && str_starts_with($exception->reason, 'stale'),
                    $this->attemptId,
                );
            } catch (Throwable $statusException) {
                Log::warning('Unable to persist failed SDG pipeline status.', [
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
                $runs->failStage($this->fileId, $this->fileChecksum, 'sdg_classification', $reason, false, $this->attemptId);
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

    private function latestCompletedAiMetadata(): ?AiMetadata
    {
        return AiMetadata::query()
            ->where('research_id', $this->researchId)
            ->where('file_id', $this->fileId)
            ->when($this->agencyId !== null, fn ($query) => $query->where('agency_id', $this->agencyId))
            ->where('processing_status', 'completed')
            ->latest('processed_at')
            ->latest('created_at')
            ->first();
    }

    private function latestCompletedPdfParsingResult(): ?PdfParsingResult
    {
        return PdfParsingResult::query()
            ->where('research_id', $this->researchId)
            ->where('file_id', $this->fileId)
            ->when($this->agencyId !== null, fn ($query) => $query->where('agency_id', $this->agencyId))
            ->where('processing_status', 'completed')
            ->latest('processed_at')
            ->latest('created_at')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function classificationPayload(AiMetadata $metadata, PdfParsingResult $pdf): array
    {
        return [
            'document_type' => $this->documentType(),
            'title' => $metadata->title,
            'abstract' => $metadata->abstract,
            'keywords' => Arr::wrap($metadata->keywords ?? []),
            'methodology' => $metadata->methodology,
            'results_and_discussion' => $metadata->results_and_discussion,
            'research_category' => $metadata->research_category ?? $metadata->category,
            'pdf_text_excerpt' => Str::limit((string) $pdf->extracted_text, 12000, ''),
        ];
    }

    private function documentType(): ?string
    {
        $file = ResearchFile::query()->find($this->fileId);
        $metadata = $file?->metadata;

        if (! is_array($metadata)) {
            return null;
        }

        $documentType = $metadata['document_type']
            ?? $metadata['documentType']
            ?? $metadata['type']
            ?? null;

        return is_string($documentType) && trim($documentType) !== ''
            ? trim($documentType)
            : null;
    }
}
