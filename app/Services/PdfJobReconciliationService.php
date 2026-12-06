<?php

namespace App\Services;

use App\Exceptions\AuthoritativeMainPdfException;
use App\Models\Mongo\PdfParsingResult;
use App\Models\Research;
use App\Models\ResearchFile;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PdfJobReconciliationService
{
    public const READY_TO_PROCESS = 'READY_TO_PROCESS';

    public const ALREADY_COMPLETED = 'ALREADY_COMPLETED';

    public const STALE_FILE_VERSION = 'STALE_FILE_VERSION';

    public const SOURCE_FILE_MISSING = 'SOURCE_FILE_MISSING';

    public const DUPLICATE_WORK = 'DUPLICATE_WORK';

    public const INVALID_REFERENCE = 'INVALID_REFERENCE';

    public const NEEDS_MANUAL_REVIEW = 'NEEDS_MANUAL_REVIEW';

    public function __construct(private readonly AuthoritativeMainPdfSelector $mainPdfSelector) {}

    /**
     * @return array{classification: string, reason: string, file: ?ResearchFile}
     */
    public function assess(
        int $researchId,
        int $fileId,
        ?int $agencyId,
        ?int $uploadedByUserId,
        bool $inspectResultStore = true,
    ): array {
        $file = ResearchFile::withTrashed()->find($fileId);
        $research = Research::withTrashed()->find($researchId);

        if (! $file || ! $research
            || (int) $file->research_id !== $researchId
            || (int) $research->id !== $researchId
            || (int) $research->agency_id !== (int) $file->agency_id
            || ($agencyId !== null && (int) $file->agency_id !== $agencyId)
            || ($uploadedByUserId !== null && (int) $file->uploaded_by !== $uploadedByUserId)) {
            return $this->result(self::INVALID_REFERENCE, 'The serialized identity does not match the authoritative records.', $file);
        }

        if ($file->report_highlight_id !== null || $file->mime_type !== 'application/pdf') {
            return $this->result(self::INVALID_REFERENCE, 'The referenced file is not an eligible main PDF.', $file);
        }

        if ($file->trashed()
            || $file->status !== 'active'
            || $file->archived_at !== null
            || $research->trashed()
            || $research->archived_at !== null
            || $research->status === 'archived'
            || $research->superseded_by_id !== null) {
            return $this->result(self::STALE_FILE_VERSION, 'The file or research record is no longer in a processable lifecycle state.', $file);
        }

        try {
            $authoritativeFile = $this->mainPdfSelector->select($research, $agencyId);
        } catch (AuthoritativeMainPdfException $exception) {
            $classification = $exception->reason === 'AMBIGUOUS_MAIN_PDF'
                ? self::NEEDS_MANUAL_REVIEW
                : self::STALE_FILE_VERSION;

            return $this->result($classification, $exception->getMessage(), $file);
        }

        if ((int) $authoritativeFile->id !== $fileId) {
            return $this->result(self::STALE_FILE_VERSION, 'A newer active main PDF is authoritative for this research record.', $file);
        }

        try {
            if (! Storage::disk($file->disk)->exists($file->path)) {
                return $this->result(self::SOURCE_FILE_MISSING, 'The authoritative source object is missing.', $file);
            }
        } catch (Throwable) {
            return $this->result(self::NEEDS_MANUAL_REVIEW, 'Source storage could not be inspected safely.', $file);
        }

        if (! $inspectResultStore) {
            if (data_get($file->metadata, 'ai_processing.pdf_parsing.status') === 'completed') {
                return $this->result(self::NEEDS_MANUAL_REVIEW, 'MySQL reports completion and requires result-store reconciliation.', $file);
            }

            return $this->result(self::READY_TO_PROCESS, 'The current active PDF exists and is eligible for guarded processing.', $file);
        }

        if (! filled(config('database.connections.mongodb.dsn'))) {
            return $this->result(self::NEEDS_MANUAL_REVIEW, 'MongoDB is not configured for result reconciliation.', $file);
        }

        try {
            $completed = PdfParsingResult::query()
                ->where('idempotency_key', $this->idempotencyKey($fileId))
                ->where('research_id', $researchId)
                ->where('file_id', $fileId)
                ->where('processing_status', 'completed')
                ->exists();
        } catch (Throwable) {
            return $this->result(self::NEEDS_MANUAL_REVIEW, 'MongoDB result state could not be inspected safely.', $file);
        }

        if ($completed) {
            return $this->result(self::ALREADY_COMPLETED, 'A completed idempotent PDF result already exists.', $file);
        }

        if (data_get($file->metadata, 'ai_processing.pdf_parsing.status') === 'completed') {
            return $this->result(self::NEEDS_MANUAL_REVIEW, 'MySQL reports completion but the MongoDB result is missing.', $file);
        }

        return $this->result(self::READY_TO_PROCESS, 'The current active PDF exists and no completed result was found.', $file);
    }

    public function idempotencyKey(int $fileId): string
    {
        return 'pdf_parsing:'.$fileId;
    }

    /** @return array{classification: string, reason: string, file: ?ResearchFile} */
    private function result(string $classification, string $reason, ?ResearchFile $file): array
    {
        return compact('classification', 'reason', 'file');
    }
}
