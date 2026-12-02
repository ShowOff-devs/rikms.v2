<?php

namespace App\Services\Reports;

use App\Models\Mongo\AiMetadata;
use App\Models\ResearchFile;
use App\Services\PlatformSettingsService;
use Illuminate\Support\Carbon;
use Throwable;

class PARAiMetadataAvailability
{
    public const SUGGESTION_FIELDS = [
        'title', 'abstract', 'methodology', 'review_of_related_literature',
        'theoretical_framework', 'results_and_discussion', 'authors', 'keywords',
    ];

    public function manualFallbackState(ResearchFile $file, ?array $run): ?string
    {
        if (! app(PlatformSettingsService::class)->aiProcessingEnabled()) {
            return 'disabled';
        }

        $status = $run['status'] ?? null;
        if (in_array($status, ['failed', 'stalled'], true)) {
            return $status;
        }
        if ($status === 'completed') {
            $state = $this->forFile($file, requireSuggestions: true);

            return $state === 'available' ? null : 'result_'.$state;
        }

        $startedAt = Carbon::make($run['queued_at'] ?? null) ?? $file->created_at;
        $wait = max(300, (int) config('rikms.ai_processing.stalled_after_seconds', 1800));

        return $startedAt?->lte(now()->subSeconds($wait)) ? 'wait_exceeded' : null;
    }

    public function manualFallbackConfirmed(ResearchFile $file): bool
    {
        return filled($file->checksum)
            && (int) data_get($file->metadata, 'par_manual_metadata_file_id') === (int) $file->id
            && data_get($file->metadata, 'par_manual_metadata_checksum') === $file->checksum;
    }

    /** @return 'available'|'missing'|'unavailable'|'unverifiable' */
    public function forFile(ResearchFile $file, bool $requireSuggestions = false): string
    {
        if (! filled(config('database.connections.mongodb.dsn'))) {
            return 'unavailable';
        }

        try {
            $result = AiMetadata::query()
                ->where('research_id', (int) $file->research_id)
                ->where('agency_id', (int) $file->agency_id)
                ->where('file_id', (int) $file->id)
                ->latest('processed_at')
                ->latest('created_at')
                ->first(['file_checksum', 'processing_status', ...($requireSuggestions ? self::SUGGESTION_FIELDS : [])]);
        } catch (Throwable) {
            return 'unavailable';
        }

        if ($result === null) {
            return 'missing';
        }

        return $result->processing_status === 'completed'
            && is_string($result->file_checksum)
            && hash_equals(strtolower((string) $file->checksum), strtolower($result->file_checksum))
            && (! $requireSuggestions || $this->hasSuggestions($result->only(self::SUGGESTION_FIELDS)))
                ? 'available'
                : 'unverifiable';
    }

    public function hasSuggestions(array $fields): bool
    {
        return collect($fields)->flatten()->contains(fn ($value): bool => is_string($value) && trim($value) !== '');
    }
}
