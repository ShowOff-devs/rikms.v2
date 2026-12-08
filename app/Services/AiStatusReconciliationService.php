<?php

namespace App\Services;

use App\Models\Research;
use App\Models\ResearchFile;
use Illuminate\Support\Facades\DB;
use MongoDB\Laravel\Eloquent\Model;

class AiStatusReconciliationService
{
    /** @return array{0: ?string, 1: bool} */
    public function reconcile(Model $result, string $pipeline, bool $repair): array
    {
        if ($repair) {
            return DB::transaction(fn () => $this->inspect($result, $pipeline, true), 3);
        }

        return $this->inspect($result, $pipeline, false);
    }

    /** @return array{0: ?string, 1: bool} */
    private function inspect(Model $result, string $pipeline, bool $repair): array
    {
        $research = Research::withTrashed()->when($repair, fn ($query) => $query->lockForUpdate())
            ->find($result->research_id);
        $file = ResearchFile::withTrashed()->when($repair, fn ($query) => $query->lockForUpdate())
            ->find($result->file_id);

        if (! $research || ! $file) {
            return ['orphaned_ai_results', false];
        }

        if ((int) $file->research_id !== (int) $research->id
            || $result->agency_id === null || $research->agency_id === null || $file->agency_id === null
            || (int) $result->agency_id !== (int) $research->agency_id
            || (int) $result->agency_id !== (int) $file->agency_id) {
            return ['ai_identity_conflicts', false];
        }

        $checksum = $file->checksum;
        $resultChecksum = $result->file_checksum;

        if (! is_string($checksum) || ! preg_match('/\A[a-f0-9]{64}\z/i', $checksum)
            || ! is_string($resultChecksum) || ! hash_equals(strtolower($checksum), strtolower($resultChecksum))) {
            return ['ai_checksum_conflicts', false];
        }

        $status = $result->processing_status;
        $metadata = is_array($file->metadata) ? $file->metadata : [];
        $currentStatus = data_get($metadata, "ai_processing.{$pipeline}.status");

        if ($currentStatus === $status) {
            return [null, false];
        }

        if (! $repair || ! in_array($status, ['completed', 'failed'], true)
            || $file->trashed() || $research->trashed()
            || $file->status !== 'active' || $file->archived_at !== null || $research->archived_at !== null
            || $research->status === 'archived' || $research->superseded_by_id !== null
            || in_array(data_get($metadata, 'ai_processing.run.status'), ['queued', 'processing'], true)) {
            return ['ai_status_mismatches', false];
        }

        data_set($metadata, "ai_processing.{$pipeline}.status", $status);
        data_set($metadata, "ai_processing.{$pipeline}.message", 'Reconciled from the stored AI result.');
        data_set($metadata, "ai_processing.{$pipeline}.updated_at", now()->toISOString());

        return ['ai_status_mismatches', $file->forceFill(['metadata' => $metadata])->save()];
    }
}
