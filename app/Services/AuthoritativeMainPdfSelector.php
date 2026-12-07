<?php

namespace App\Services;

use App\Exceptions\AuthoritativeMainPdfException;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Services\Reports\ResearchFileTypePolicy;

class AuthoritativeMainPdfSelector
{
    public function __construct(private readonly ResearchFileTypePolicy $fileTypePolicy) {}

    /**
     * Resolve the one active main PDF for this exact research version.
     *
     * @throws AuthoritativeMainPdfException
     */
    public function select(Research $research, ?int $expectedAgencyId = null, bool $lock = false): ResearchFile
    {
        return $this->resolve($research, $expectedAgencyId, $lock, historical: false);
    }

    public function selectForReview(Research $research): ResearchFile
    {
        return $this->resolve($research, null, false, historical: true);
    }

    private function resolve(Research $research, ?int $expectedAgencyId, bool $lock, bool $historical): ResearchFile
    {
        if ($research->trashed()
            || $research->agency_id === null
            || ($expectedAgencyId !== null && (int) $research->agency_id !== $expectedAgencyId)
            || (! $historical && ($research->archived_at !== null
                || $research->status === 'archived'
                || $research->superseded_by_id !== null))
        ) {
            throw new AuthoritativeMainPdfException(
                'STALE_RESEARCH_VERSION',
                'This research version does not have an editable authoritative PDF.',
            );
        }

        $fileType = $this->fileTypePolicy->mainFileType($research);

        if ($fileType === null) {
            throw new AuthoritativeMainPdfException(
                'UNKNOWN_MAIN_FILE_ROLE',
                'The authoritative main-file role cannot be determined for this document type.',
            );
        }

        $query = ResearchFile::query()
            ->where('research_id', $research->id)
            ->where('agency_id', $research->agency_id)
            ->whereNull('report_highlight_id')
            ->whereNull('archived_at')
            ->where('status', 'active')
            ->where('file_type', $fileType)
            ->where('mime_type', 'application/pdf')
            ->orderBy('id')
            ->limit(2);

        if ($lock) {
            $query->lockForUpdate();
        }

        $files = $query->get();

        if ($files->isEmpty()) {
            throw new AuthoritativeMainPdfException(
                'MAIN_PDF_NOT_FOUND',
                'No active authoritative main PDF is available for this research version.',
            );
        }

        if ($files->count() !== 1) {
            throw new AuthoritativeMainPdfException(
                'AMBIGUOUS_MAIN_PDF',
                'Multiple active main PDFs exist. Resolve the file identity before running or applying AI results.',
            );
        }

        return $files->first();
    }
}
