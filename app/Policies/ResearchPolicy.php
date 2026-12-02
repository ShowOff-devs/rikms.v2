<?php

namespace App\Policies;

use App\Models\ArchiveRecord;
use App\Models\Research;
use App\Models\User;
use App\Support\Statuses;

class ResearchPolicy
{
    public function createAgencyDraft(User $user): bool
    {
        return $user->isAgencyAdmin() && $user->agency_id !== null;
    }

    public function updateAgencyDraft(User $user, Research $research): bool
    {
        return $this->ownsAgencyResearch($user, $research)
            && $user->isActive()
            && in_array($research->status, [Statuses::RESEARCH_DRAFT, 'rejected'], true)
            && $research->archived_at === null;
    }

    public function submit(User $user, Research $research): bool
    {
        return $this->ownsAgencyResearch($user, $research)
            && in_array($research->status, [Statuses::RESEARCH_DRAFT, 'rejected'], true)
            && $research->archived_at === null;
    }

    public function uploadFile(User $user, Research $research): bool
    {
        return $this->ownsAgencyResearch($user, $research)
            && in_array($research->status, [Statuses::RESEARCH_DRAFT, 'rejected'], true)
            && $research->archived_at === null;
    }

    public function createRevision(User $user, Research $research): bool
    {
        return $this->ownsAgencyResearch($user, $research)
            && $research->status === Statuses::RESEARCH_PUBLISHED
            && $research->archived_at === null;
    }

    public function moderate(User $user, Research $research): bool
    {
        return $user->isSuperAdmin() && $research->archived_at === null;
    }

    public function restore(User $user, Research $research): bool
    {
        return $user->isSuperAdmin() && $research->archived_at !== null;
    }

    public function archiveAgencyResearch(User $user, Research $research): bool
    {
        return $this->ownsAgencyResearch($user, $research)
            && $user->isActive()
            && $user->hasPermission('archive.manage')
            && in_array($research->status, [Statuses::RESEARCH_DRAFT, 'rejected'], true)
            && $research->archived_at === null;
    }

    public function restoreAgencyArchive(User $user, Research $research, ArchiveRecord $archiveRecord): bool
    {
        return $user->hasPermission('archive.restore')
            && $this->ownsAgencyArchive($user, $research, $archiveRecord);
    }

    public function deleteAgencyArchive(User $user, Research $research, ArchiveRecord $archiveRecord): bool
    {
        return $user->hasPermission('archive.manage')
            && $this->ownsAgencyArchive($user, $research, $archiveRecord);
    }

    private function ownsAgencyResearch(User $user, Research $research): bool
    {
        return $user->isAgencyAdmin()
            && $user->agency_id !== null
            && (int) $research->agency_id === (int) $user->agency_id;
    }

    private function ownsAgencyArchive(User $user, Research $research, ArchiveRecord $archiveRecord): bool
    {
        if (! $this->ownsAgencyResearch($user, $research)
            || ! $user->isActive()
            || $research->status !== Statuses::RESEARCH_ARCHIVED
            || $research->archived_at === null
            || $archiveRecord->restored_at !== null
            || $archiveRecord->archivable_type !== $research->getMorphClass()
            || (int) $archiveRecord->archivable_id !== (int) $research->id
            || $research->archived_by === null
            || (int) $research->archived_by !== (int) $archiveRecord->archived_by
        ) {
            return false;
        }

        $metadata = $archiveRecord->metadata;

        if (! is_array($metadata)
            || ($metadata['scope'] ?? null) !== 'agency'
            || ! in_array($metadata['previous_status'] ?? null, [Statuses::RESEARCH_DRAFT, 'rejected'], true)
        ) {
            return false;
        }

        $archiver = $archiveRecord->relationLoaded('archivedBy')
            ? $archiveRecord->archivedBy
            : $archiveRecord->archivedBy()->first();

        return $archiver instanceof User
            && ! $archiver->isSuperAdmin()
            && $archiver->isAgencyAdmin()
            && $archiver->agency_id !== null
            && (int) $archiver->agency_id === (int) $research->agency_id;
    }
}
