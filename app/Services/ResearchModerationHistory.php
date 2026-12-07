<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Research;
use App\Models\ResearchApproval;
use App\Models\User;
use Illuminate\Support\Collection;

class ResearchModerationHistory
{
    public const ACTIONS = [
        'research.approved' => 'Approved',
        'research.approved_published' => 'Approved and published',
        'research.rejected' => 'Revision requested',
        'research.published' => 'Published',
        'research.returned' => 'Returned to draft',
        'research.archived' => 'Archived',
        'research.restored' => 'Restored',
        'research.superseded' => 'Superseded',
        'research.duplicate.dismissed' => 'Duplicate alert dismissed',
        'research.duplicate.flagged' => 'Flagged for duplicate review',
        'research.duplicate.resolved' => 'Duplicate review resolved',
    ];

    public function forVersions(Research $selected, Collection $versions, User $viewer): Collection
    {
        $versionIds = $versions->pluck('id')->all();
        $audits = AuditLog::query()
            ->where('auditable_type', $selected->getMorphClass())
            ->whereIn('auditable_id', $versionIds)
            ->whereIn('event', array_keys(self::ACTIONS))
            ->with('user:id,name')
            ->orderByDesc('id')
            ->get();
        $decisions = ResearchApproval::query()
            ->whereIn('research_id', $versionIds)
            ->with('reviewer:id,name')
            ->orderByDesc('id')
            ->get()
            ->keyBy('id');
        $linkedDecisions = [];
        $agencyScoped = $viewer->adminAccessScope() === 'agency';
        $visibleDuplicateSources = $agencyScoped ? Research::query()
            ->where('agency_id', $selected->agency_id)
            ->whereIn('id', $audits->map(fn (AuditLog $audit) => $audit->metadata['original_research_id'] ?? null)->filter()->unique()->all())
            ->pluck('id')->flip() : collect();

        $history = $audits->toBase()->map(function (AuditLog $audit) use ($decisions, &$linkedDecisions, $agencyScoped, $visibleDuplicateSources): array {
            $metadata = $audit->metadata ?? [];
            $decision = $decisions->get($metadata['decision_id'] ?? null);
            if ($decision && (int) $decision->research_id !== (int) $audit->auditable_id) {
                $decision = null;
            }
            if ($decision) {
                $linkedDecisions[$decision->id] = true;
            }

            $duplicateAction = str_starts_with($audit->event, 'research.duplicate.');
            $notesRestricted = $duplicateAction && $agencyScoped
                && ! $visibleDuplicateSources->has($metadata['original_research_id'] ?? null);

            return [
                'id' => 'audit-'.$audit->id,
                'research_id' => (int) $audit->auditable_id,
                'action' => match ($metadata['outcome'] ?? null) {
                    'confirmed_duplicate' => 'Confirmed duplicate',
                    'not_duplicate' => 'Cleared as not duplicate',
                    default => self::ACTIONS[$audit->event],
                },
                'at' => $audit->created_at?->toISOString(),
                'reviewer' => $audit->user?->name ?? $decision?->reviewer?->name,
                'issue_type' => $metadata['issue_type'] ?? $decision?->issue_type,
                'remarks' => $notesRestricted ? null : ($metadata['reason'] ?? $metadata['notes'] ?? $decision?->remarks),
                'remarks_restricted' => $notesRestricted,
                'from_status' => $audit->old_values['status'] ?? null,
                'to_status' => $audit->new_values['status'] ?? null,
            ];
        });

        // Keep decisions from before audit-to-decision links were recorded.
        foreach ($decisions as $decision) {
            if (isset($linkedDecisions[$decision->id])) {
                continue;
            }

            $notesRestricted = $agencyScoped && ($decision->status === 'flagged'
                || in_array($decision->issue_type, ['possible_duplicate', 'duplicate_research'], true));
            $history->push([
                'id' => 'decision-'.$decision->id,
                'research_id' => (int) $decision->research_id,
                'action' => match ($decision->status) {
                    'approved' => 'Approved',
                    'rejected' => 'Revision requested',
                    'draft' => 'Returned to draft',
                    'flagged' => 'Flagged for review',
                    default => ucfirst(str_replace('_', ' ', $decision->status)),
                },
                'at' => $decision->reviewed_at?->toISOString(),
                'reviewer' => $decision->reviewer?->name,
                'issue_type' => $decision->issue_type,
                'remarks' => $notesRestricted ? null : $decision->remarks,
                'remarks_restricted' => $notesRestricted,
                'from_status' => null,
                'to_status' => null,
            ]);
        }

        return $history->sortByDesc('at')->values();
    }
}
