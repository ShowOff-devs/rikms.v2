import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    getDuplicateInvestigations,
    resolveDuplicateInvestigation,
} from '@/lib/admin/research-moderation-service';
import type {
    DuplicateInvestigation,
    DuplicateOutcome,
} from '@/lib/admin/research-moderation-service';
import { apiMessage } from '@/lib/api-client';
import { DuplicateMatchEvidence } from './DuplicateMatchEvidence';

function ResolveInvestigation({
    investigation,
    onResolved,
}: {
    investigation: DuplicateInvestigation;
    onResolved: () => void;
}) {
    const [outcome, setOutcome] = useState<DuplicateOutcome | ''>('');
    const [notes, setNotes] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    async function save() {
        if (!outcome || saving || notes.trim().length < 10) {
            return;
        }

        setSaving(true);
        setError(null);

        try {
            await resolveDuplicateInvestigation(
                investigation.id,
                outcome,
                notes.trim(),
            );
            onResolved();
        } catch (caught) {
            setError(
                apiMessage(caught, 'Unable to resolve this investigation.'),
            );
        } finally {
            setSaving(false);
        }
    }

    return (
        <form
            className="space-y-3"
            onSubmit={(event) => {
                event.preventDefault();
                void save();
            }}
        >
            <label className="block text-sm">
                <span className="font-medium">Investigation outcome</span>
                <select
                    className="mt-1 block w-full rounded border border-slate-300 p-2"
                    value={outcome}
                    disabled={saving}
                    onChange={(event) =>
                        setOutcome(event.target.value as DuplicateOutcome | '')
                    }
                >
                    <option value="">Choose an outcome</option>
                    <option value="not_duplicate">Not a duplicate</option>
                    <option value="confirmed_duplicate">
                        Confirmed duplicate
                    </option>
                </select>
            </label>
            {outcome === 'confirmed_duplicate' && (
                <p className="text-xs text-amber-900">
                    The matching record cannot be published. If it is already
                    published, use Archive Research to remove it from the
                    repository.
                </p>
            )}
            <label className="block text-sm">
                <span className="font-medium">Resolution rationale</span>
                <textarea
                    className="mt-1 block w-full rounded border border-slate-300 p-2"
                    rows={3}
                    minLength={10}
                    maxLength={2000}
                    value={notes}
                    onChange={(event) => setNotes(event.target.value)}
                    disabled={saving}
                    required
                />
            </label>
            {error && (
                <p role="alert" className="text-sm text-red-700">
                    {error}
                </p>
            )}
            <Button
                type="submit"
                size="sm"
                disabled={!outcome || saving || notes.trim().length < 10}
            >
                {saving ? 'Resolving…' : 'Resolve investigation'}
            </Button>
        </form>
    );
}

export function DuplicateInvestigationPanel({
    revision,
    onResolved,
}: {
    revision: number;
    onResolved: () => void;
}) {
    const { auth } = usePage().props;
    const canResolve = auth.adminPermissions?.some(
        (permission) =>
            permission === '*' || permission === 'research_moderation.manage',
    );
    const [page, setPage] = useState(1);
    const [retry, setRetry] = useState(0);
    const [result, setResult] = useState<Awaited<
        ReturnType<typeof getDuplicateInvestigations>
    > | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [feedback, setFeedback] = useState('');

    useEffect(() => {
        const controller = new AbortController();
        getDuplicateInvestigations(page, controller.signal)
            .then((loaded) => {
                if (!controller.signal.aborted) {
                    setError(null);
                    setResult(loaded);
                }
            })
            .catch((caught: unknown) => {
                if (!controller.signal.aborted) {
                    setError(
                        apiMessage(
                            caught,
                            'Unable to load duplicate investigations.',
                        ),
                    );
                }
            });

        return () => controller.abort();
    }, [page, retry, revision]);

    return (
        <section
            className="space-y-3 rounded-xl border border-slate-200 bg-white p-5"
            aria-label="Duplicate investigations"
        >
            <div>
                <h2 className="text-sm font-bold text-slate-900">
                    Duplicate investigations
                </h2>
                <p className="text-xs text-slate-600">
                    An open investigation blocks publication of the matching
                    record.
                </p>
            </div>
            {feedback && (
                <p role="status" className="text-sm text-emerald-800">
                    {feedback}
                </p>
            )}
            {error ? (
                <div className="space-y-2">
                    <p role="alert" className="text-sm text-red-700">
                        {error}
                    </p>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => {
                            setError(null);
                            setRetry((value) => value + 1);
                        }}
                    >
                        Retry
                    </Button>
                </div>
            ) : !result ? (
                <p role="status" className="text-sm text-slate-600">
                    Loading investigations…
                </p>
            ) : result.investigations.length === 0 ? (
                <p className="text-sm text-slate-600">
                    No open duplicate investigations.
                </p>
            ) : (
                <>
                    {result.investigations.map((item) => (
                        <details
                            key={item.id}
                            className="rounded-lg border border-slate-200"
                        >
                            <summary className="cursor-pointer px-3 py-2 text-sm font-medium">
                                {item.match.matchingTitle} ·{' '}
                                {item.match.matchingAgency}
                            </summary>
                            <div className="space-y-3 border-t border-slate-200 p-3">
                                {item.notes && (
                                    <p className="text-sm whitespace-pre-line">
                                        Flag rationale: {item.notes}
                                    </p>
                                )}
                                <DuplicateMatchEvidence match={item.match} />
                                {canResolve && (
                                    <ResolveInvestigation
                                        investigation={item}
                                        onResolved={() => {
                                            setFeedback(
                                                'Investigation resolved.',
                                            );
                                            setResult(null);
                                            onResolved();
                                        }}
                                    />
                                )}
                            </div>
                        </details>
                    ))}
                    {result.pagination.last_page > 1 && (
                        <nav
                            className="flex items-center gap-2 text-xs"
                            aria-label="Duplicate investigation pages"
                        >
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={result.pagination.current_page === 1}
                                onClick={() => {
                                    setResult(null);
                                    setPage(result.pagination.current_page - 1);
                                }}
                            >
                                Previous
                            </Button>
                            <span>
                                Page {result.pagination.current_page} of{' '}
                                {result.pagination.last_page}
                            </span>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={
                                    result.pagination.current_page ===
                                    result.pagination.last_page
                                }
                                onClick={() => {
                                    setResult(null);
                                    setPage(result.pagination.current_page + 1);
                                }}
                            >
                                Next
                            </Button>
                        </nav>
                    )}
                </>
            )}
        </section>
    );
}
