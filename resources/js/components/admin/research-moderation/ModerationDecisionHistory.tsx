import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    moderationIssueTypeLabels,
    normalizeModerationIssueType,
} from '@/data/research-moderation-options';
import type { ResearchVersionTimeline } from './ModerationVersionTimeline';

export type PriorModerationDecision = {
    id: string;
    research_id: number;
    action: string;
    at: string | null;
    reviewer: string | null;
    issue_type: string | null;
    remarks: string | null;
    remarks_restricted: boolean;
    from_status: string | null;
    to_status: string | null;
};

const pageSize = 5;
const dateFormatter = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
});

export function ModerationDecisionHistory({
    decisions,
    versions,
    selectedId,
}: {
    decisions: PriorModerationDecision[];
    versions: ResearchVersionTimeline['versions'];
    selectedId: string;
}) {
    const [versionFilter, setVersionFilter] = useState('all');
    const [limit, setLimit] = useState(pageSize);
    const versionNumbers = new Map(
        versions.map((version) => [version.id, version.revision_number ?? 1]),
    );
    const visibleDecisions =
        versionFilter === 'all'
            ? decisions
            : decisions.filter(
                  (decision) => String(decision.research_id) === versionFilter,
              );

    return (
        <section
            aria-label="Prior moderation decisions"
            className="space-y-3 border-t border-slate-200 pt-4"
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h4 className="font-semibold text-slate-900">
                        Prior moderation decisions
                    </h4>
                    <p aria-live="polite" className="text-xs text-slate-600">
                        {visibleDecisions.length}{' '}
                        {visibleDecisions.length === 1
                            ? 'decision'
                            : 'decisions'}
                    </p>
                </div>
                {versions.length > 1 && decisions.length > 0 && (
                    <label className="flex min-w-0 items-center gap-2 text-xs font-medium text-slate-700">
                        <span>Version</span>
                        <select
                            value={versionFilter}
                            onChange={(event) => {
                                setVersionFilter(event.target.value);
                                setLimit(pageSize);
                            }}
                            className="min-w-0 rounded-md border border-slate-300 bg-white px-2 py-1.5"
                        >
                            <option value="all">All versions</option>
                            {versions.map((version) => (
                                <option
                                    key={version.id}
                                    value={String(version.id)}
                                >
                                    Version {version.revision_number ?? 1} (#
                                    {version.id})
                                    {String(version.id) === selectedId
                                        ? ' · Selected'
                                        : ''}
                                </option>
                            ))}
                        </select>
                    </label>
                )}
            </div>

            {visibleDecisions.length ? (
                <ol className="divide-y divide-slate-200 rounded-lg border border-slate-200">
                    {visibleDecisions.slice(0, limit).map((decision) => (
                        <li key={decision.id} className="space-y-1.5 px-3 py-3">
                            <div className="flex flex-wrap items-baseline justify-between gap-x-2 gap-y-1">
                                <p className="font-semibold text-slate-900">
                                    {decision.action}
                                </p>
                                <span className="text-xs text-slate-600">
                                    Version{' '}
                                    {versionNumbers.get(decision.research_id)}{' '}
                                    (#{decision.research_id})
                                    {String(decision.research_id) ===
                                        selectedId && ' · Selected'}
                                </span>
                            </div>
                            <p className="flex flex-wrap gap-x-2 text-xs text-slate-600">
                                <span>
                                    {decision.reviewer ??
                                        'Reviewer unavailable'}
                                </span>
                                {decision.at ? (
                                    <time dateTime={decision.at}>
                                        ·{' '}
                                        {dateFormatter.format(
                                            new Date(decision.at),
                                        )}
                                    </time>
                                ) : (
                                    <span>· Date unavailable</span>
                                )}
                            </p>
                            {decision.from_status &&
                                decision.to_status &&
                                decision.from_status !== decision.to_status && (
                                    <p className="text-xs text-slate-700 capitalize">
                                        {decision.from_status.replaceAll(
                                            '_',
                                            ' ',
                                        )}{' '}
                                        →{' '}
                                        {decision.to_status.replaceAll(
                                            '_',
                                            ' ',
                                        )}
                                    </p>
                                )}
                            {decision.issue_type && (
                                <p className="text-xs font-medium text-slate-700">
                                    {
                                        moderationIssueTypeLabels[
                                            normalizeModerationIssueType(
                                                decision.issue_type,
                                            )
                                        ]
                                    }
                                </p>
                            )}
                            {decision.remarks_restricted ? (
                                <p className="text-xs text-slate-600">
                                    Duplicate review notes are restricted.
                                </p>
                            ) : decision.remarks?.trim() ? (
                                <blockquote className="border-l-2 border-slate-300 pl-3 text-sm break-words whitespace-pre-line text-slate-700">
                                    {decision.remarks}
                                </blockquote>
                            ) : null}
                        </li>
                    ))}
                </ol>
            ) : (
                <p className="rounded-md bg-slate-50 px-3 py-2 text-xs text-slate-600">
                    No prior decisions recorded for{' '}
                    {versionFilter === 'all'
                        ? 'these versions'
                        : 'this version'}
                    .
                </p>
            )}
            {visibleDecisions.length > limit && (
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={() => setLimit((current) => current + pageSize)}
                >
                    Show {Math.min(pageSize, visibleDecisions.length - limit)}{' '}
                    more
                </Button>
            )}
        </section>
    );
}
