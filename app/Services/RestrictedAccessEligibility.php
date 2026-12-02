<?php

namespace App\Services;

use App\Exceptions\AuthoritativeMainPdfException;
use App\Models\AccessRequest;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Support\Statuses;
use Illuminate\Support\Facades\Storage;
use Throwable;

class RestrictedAccessEligibility
{
    public function __construct(private readonly AuthoritativeMainPdfSelector $mainPdf) {}

    /** @return array{0: ?string, 1: ?ResearchFile} */
    public function inspect(AccessRequest $request, ?Research $research, bool $lockFile = false): array
    {
        $reason = match (true) {
            $research === null => 'research_missing',
            $request->research_id === null || (int) $request->research_id !== (int) $research->id,
            $request->agency_id === null || $research->agency_id === null,
            (int) $request->agency_id !== (int) $research->agency_id => 'ownership_invalid',
            $research->trashed() => 'research_deleted',
            $research->archived_at !== null || $research->status === Statuses::RESEARCH_ARCHIVED => 'research_archived',
            $research->superseded_by_id !== null => 'research_superseded',
            $research->status === Statuses::RESEARCH_DRAFT => 'research_draft',
            $research->status !== Statuses::RESEARCH_PUBLISHED => 'research_unpublished',
            $research->agency?->status !== 'active' || $research->agency?->archived_at !== null => 'agency_inactive',
            ! in_array($research->access_level, ['restricted', 'request_required'], true),
            $research->embargo_until?->isFuture() === true => 'research_access_ineligible',
            default => null,
        };

        if ($reason !== null) {
            return [$reason, null];
        }

        try {
            $file = $this->mainPdf->select($research, (int) $request->agency_id, $lockFile);
        } catch (AuthoritativeMainPdfException) {
            return ['document_ineligible', null];
        }

        if ($file->visibility !== 'private'
            || ! in_array($file->access_level, ['restricted', 'request_required', 'private'], true)
            || $file->disk === 'public'
            || data_get(config('filesystems.disks'), $file->disk.'.visibility') === 'public'
            || blank($file->path)) {
            return ['document_ineligible', null];
        }

        return [null, $file];
    }

    public function objectAvailable(ResearchFile $file): bool
    {
        try {
            return Storage::disk($file->disk)->fileExists($file->path);
        } catch (Throwable) {
            return false;
        }
    }

    public function grantIdentity(AccessRequest $request, Research $research, ResearchFile $file): string
    {
        return hash('sha256', json_encode([
            'restricted-access-v1',
            $request->id,
            $request->access_token_hash,
            $request->requested_by,
            $request->recipientEmail(),
            $research->id,
            $research->agency_id,
            $research->published_at?->toISOString(),
            $research->restored_at?->toISOString(),
            $file->id,
            $file->disk,
            $file->path,
            $file->checksum,
            $file->size_bytes,
            $file->restored_at?->toISOString(),
        ], JSON_THROW_ON_ERROR));
    }

    public function message(string $reason): string
    {
        return match ($reason) {
            'research_draft' => 'The research is a draft and must be published before access can be approved.',
            'research_archived' => 'The research has been archived.',
            'research_deleted' => 'The research has been deleted.',
            'research_unpublished' => 'The research is not published.',
            'document_ineligible' => 'An eligible private main PDF is unavailable.',
            'research_access_ineligible' => 'The research does not currently allow restricted-file requests.',
            default => 'The research is no longer available for access approval.',
        };
    }
}
