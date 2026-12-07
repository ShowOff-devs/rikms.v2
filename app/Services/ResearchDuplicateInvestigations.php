<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Research;
use Illuminate\Support\Collection;

class ResearchDuplicateInvestigations
{
    public const FLAGGED = 'research.duplicate.flagged';

    public const RESOLVED = 'research.duplicate.resolved';

    public function latest(?Research $matching = null): Collection
    {
        return AuditLog::query()
            ->where('auditable_type', (new Research)->getMorphClass())
            ->whereIn('event', [self::FLAGGED, self::RESOLVED])
            ->when($matching !== null, fn ($query) => $query->where('auditable_id', $matching->id))
            ->orderBy('id')
            ->get()
            ->filter(fn (AuditLog $log): bool => filled($log->metadata['pair_key'] ?? null))
            ->keyBy(fn (AuditLog $log): string => $log->metadata['pair_key']);
    }

    public function publicationBlock(Research $research): ?string
    {
        $latest = $this->latest($research);
        if ($latest->contains(fn (AuditLog $log): bool => ($log->metadata['outcome'] ?? null) === 'confirmed_duplicate')) {
            return 'confirmed_duplicate';
        }

        return $latest->contains(fn (AuditLog $log): bool => $log->event === self::FLAGGED) ? 'investigating' : null;
    }
}
