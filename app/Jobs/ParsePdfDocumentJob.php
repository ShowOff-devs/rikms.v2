<?php

namespace App\Jobs;

use App\Exceptions\PermanentAiPipelineException;
use App\Exceptions\PermanentPdfJobException;
use App\Jobs\Concerns\FencesAiPipelineAttempt;
use App\Models\ResearchFile;
use App\Services\AI\PdfTextExtractionService;
use App\Services\AiPipelineResultWriter;
use App\Services\AiPipelineRunManager;
use App\Services\PdfJobReconciliationService;
use App\Services\PlatformSettingsService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ParsePdfDocumentJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use FencesAiPipelineAttempt, Queueable;

    public int $timeout = 120;

    public int $tries = 3;

    public int $uniqueFor = 300;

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
        ?PdfTextExtractionService $extractor = null,
        ?PdfJobReconciliationService $reconciler = null,
        ?AiPipelineRunManager $runs = null,
    ): void {
        $runs ??= app(AiPipelineRunManager::class);

        if (! $this->canStartLegacyPipeline()) {
            return;
        }

        if (! $this->startPipelineStage($runs)) {
            return;
        }

        if (! app(PlatformSettingsService::class)->aiProcessingEnabled()) {
            $this->publishForAttempt(fn () => $writer->markAiProcessingSkipped($this->fileId));

            if ($this->fileChecksum) {
                throw new RuntimeException('AI-assisted processing is disabled.');
            }

            return;
        }

        if (! $writer->mongodbConfigured()) {
            $this->publishForAttempt(fn () => $writer->markAiProcessingSkipped($this->fileId, 'MONGODB_URI is not configured.'));

            if ($this->fileChecksum) {
                throw new RuntimeException('MongoDB is not configured for AI processing.');
            }

            return;
        }

        $extractor ??= app(PdfTextExtractionService::class);
        $reconciler ??= app(PdfJobReconciliationService::class);
        $assessment = $reconciler->assess($this->researchId, $this->fileId, $this->agencyId, $this->uploadedByUserId, false);
        $file = $assessment['file'];

        if ($assessment['classification'] === PdfJobReconciliationService::ALREADY_COMPLETED) {
            Log::info('PDF parsing skipped because the idempotent result is already complete.', $this->safeContext($file, 'already_completed'));
            $this->completePipelineStage($runs);

            return;
        }

        if ($assessment['classification'] !== PdfJobReconciliationService::READY_TO_PROCESS) {
            $reason = strtolower($assessment['classification']);

            if ($assessment['classification'] === PdfJobReconciliationService::SOURCE_FILE_MISSING) {
                $this->publishForAttempt(fn () => $writer->writePdfParsingResult(
                    $this->researchId,
                    $this->fileId,
                    $this->agencyId,
                    $this->uploadedByUserId,
                    $this->failedResult('The authoritative PDF source is missing.'),
                ));
            }

            Log::warning('PDF parsing job rejected by authoritative identity and lifecycle checks.', $this->safeContext($file, $reason));
            $this->failPermanently($reason, $runs);

            return;
        }

        if (! $file instanceof ResearchFile) {
            $this->failPermanently('invalid_reference', $runs);

            return;
        }

        $temporaryPath = null;
        $result = null;

        try {
            $temporaryPath = $this->materializeVerifiedSource($file);
            Log::debug('Starting verified PDF text extraction.', $this->safeContext($file, 'started'));
            $result = $extractor->extract($temporaryPath);
        } catch (PermanentPdfJobException $exception) {
            $this->failPermanently($exception->reason, $runs);

            return;
        } finally {
            if (is_string($temporaryPath) && is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }

        $this->publishForAttempt(fn () => $writer->writePdfParsingResult(
            $this->researchId,
            $this->fileId,
            $this->agencyId,
            $this->uploadedByUserId,
            $result,
        ));

        Log::log(
            ($result['success'] ?? false) ? 'info' : 'warning',
            ($result['success'] ?? false) ? 'Verified PDF text extraction completed.' : 'Verified PDF text extraction failed permanently.',
            array_merge($this->safeContext($file, ($result['success'] ?? false) ? 'completed' : 'parse_failed'), [
                'text_length' => strlen((string) ($result['text'] ?? '')),
            ]),
        );

        if (! ($result['success'] ?? false)) {
            $this->failPermanently('parse_failed', $runs);

            return;
        }

        $this->completePipelineStage($runs);
    }

    /** @return array<int, WithoutOverlapping> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->uniqueId()))
                ->releaseAfter(15)
                ->expireAfter(150),
        ];
    }

    public function uniqueId(): string
    {
        return 'pdf-parsing:'.$this->fileId;
    }

    public function failed(?Throwable $exception): void
    {
        if ($this->fileChecksum) {
            try {
                app(AiPipelineRunManager::class)->failStage(
                    $this->fileId,
                    $this->fileChecksum,
                    'pdf_parsing',
                    $exception instanceof PermanentAiPipelineException || $exception instanceof PermanentPdfJobException
                        ? ($exception->reason ?? 'permanent_failure')
                        : 'PDF parsing exhausted its retry limit.',
                    $exception instanceof PermanentAiPipelineException && str_starts_with($exception->reason, 'stale'),
                    $this->attemptId,
                );
            } catch (Throwable $statusException) {
                Log::warning('Unable to persist failed PDF pipeline status.', [
                    'research_id' => $this->researchId,
                    'file_id' => $this->fileId,
                    'error' => $statusException->getMessage(),
                ]);
            }
        }

        Log::error('PDF parsing job exhausted retries or failed permanently.', [
            'research_id' => $this->researchId,
            'file_id' => $this->fileId,
            'reason' => $exception instanceof PermanentPdfJobException ? $exception->reason : 'transient_failure',
        ]);
    }

    private function materializeVerifiedSource(ResearchFile $file): string
    {
        $storage = Storage::disk($file->disk);
        $expectedSize = max(0, (int) $file->size_bytes);
        $maximumBytes = max(1, (int) config('rikms.uploads.clamav_stream_max_length_mb', 100)) * 1024 * 1024;

        if ($expectedSize <= 0 || $expectedSize > $maximumBytes) {
            throw new PermanentPdfJobException('invalid_source_size');
        }

        try {
            $source = $storage->readStream($file->path);
        } catch (Throwable $exception) {
            throw new RuntimeException('The PDF source could not be read from storage.', previous: $exception);
        }

        if (! is_resource($source)) {
            throw new RuntimeException('The PDF source could not be read from storage.');
        }

        $temporaryDirectory = $this->temporaryDirectory();
        $temporaryPath = @tempnam($temporaryDirectory, 'rikms-pdf-');

        if (! is_string($temporaryPath) || $temporaryPath === '') {
            fclose($source);

            throw new RuntimeException('A private PDF processing workspace could not be created.');
        }

        @chmod($temporaryPath, 0600);
        $destination = @fopen($temporaryPath, 'wb');

        if (! is_resource($destination)) {
            fclose($source);
            @unlink($temporaryPath);

            throw new RuntimeException('A private PDF processing workspace could not be opened.');
        }

        $hash = hash_init('sha256');
        $bytes = 0;
        $deadline = microtime(true) + max(1.0, (float) config('rikms.uploads.scan_read_timeout_seconds', 120));

        try {
            while (! feof($source)) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('The PDF source read timed out.');
                }

                $chunk = fread($source, 1024 * 1024);

                if ($chunk === false || ($chunk === '' && ! feof($source))) {
                    throw new RuntimeException('The PDF source stream ended unexpectedly.');
                }

                if ($chunk === '') {
                    continue;
                }

                $bytes += strlen($chunk);

                if ($bytes > $maximumBytes || $bytes > $expectedSize) {
                    throw new PermanentPdfJobException('source_size_changed');
                }

                hash_update($hash, $chunk);

                if (fwrite($destination, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('The PDF processing workspace could not be written.');
                }
            }
        } catch (Throwable $exception) {
            @unlink($temporaryPath);

            throw $exception;
        } finally {
            fclose($source);
            fclose($destination);
        }

        $actualChecksum = hash_final($hash);

        if ($bytes !== $expectedSize
            || ! is_string($file->checksum)
            || $file->checksum === ''
            || ! hash_equals(strtolower($file->checksum), strtolower($actualChecksum))) {
            @unlink($temporaryPath);

            throw new PermanentPdfJobException('source_checksum_mismatch');
        }

        return $temporaryPath;
    }

    private function temporaryDirectory(): string
    {
        $configured = (string) config('rikms.uploads.scan_temp_directory', sys_get_temp_dir());
        $directory = realpath($configured);
        $public = realpath(public_path());

        if (! is_string($directory)
            || ! is_dir($directory)
            || ! is_writable($directory)
            || (is_string($public) && ($directory === $public
                || str_starts_with(str_replace('\\', '/', $directory), rtrim(str_replace('\\', '/', $public), '/').'/')))) {
            throw new RuntimeException('The private PDF processing workspace is unavailable.');
        }

        return $directory;
    }

    /** @return array{success: false, text: string, method: string, error: string, page_count: null} */
    private function failedResult(string $message): array
    {
        return [
            'success' => false,
            'text' => '',
            'method' => 'smalot/pdfparser',
            'error' => $message,
            'page_count' => null,
        ];
    }

    /** @return array<string, int|string|null> */
    private function safeContext(?ResearchFile $file, string $status): array
    {
        return [
            'research_id' => $this->researchId,
            'file_id' => $this->fileId,
            'agency_id' => $this->agencyId,
            'status' => $status,
            'source_reference_hash' => $file ? hash('sha256', $file->disk.'|'.$file->path) : null,
            'file_size' => $file?->size_bytes,
        ];
    }

    private function startPipelineStage(AiPipelineRunManager $runs): bool
    {
        if ($this->fileChecksum) {
            try {
                $runs->startStage($this->researchId, $this->fileId, $this->agencyId, $this->fileChecksum, 'pdf_parsing', $this->attemptId);
            } catch (PermanentAiPipelineException $exception) {
                if ($this->job) {
                    $this->fail($exception);

                    return false;
                }

                throw $exception;
            }
        }

        return true;
    }

    private function completePipelineStage(AiPipelineRunManager $runs): void
    {
        if ($this->fileChecksum) {
            $runs->completeStage($this->fileId, $this->fileChecksum, 'pdf_parsing', $this->attemptId);
        }
    }

    private function failPermanently(string $reason, AiPipelineRunManager $runs): void
    {
        if ($this->fileChecksum) {
            try {
                $runs->failStage(
                    $this->fileId,
                    $this->fileChecksum,
                    'pdf_parsing',
                    $reason,
                    str_starts_with($reason, 'stale') || str_contains($reason, 'superseded'),
                    $this->attemptId,
                );
            } catch (Throwable) {
                // The run may already be stale or removed; the queue job must still terminate.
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
