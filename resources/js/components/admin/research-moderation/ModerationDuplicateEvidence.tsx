import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { getDuplicateResearchMatches } from '@/lib/admin/research-moderation-service';
import { apiMessage } from '@/lib/api-client';
import { DuplicateMatchEvidence } from './DuplicateMatchEvidence';

export function ModerationDuplicateEvidence({
    researchId,
}: {
    researchId: string;
}) {
    const [page, setPage] = useState(1);
    const [retry, setRetry] = useState(0);
    const [result, setResult] = useState<Awaited<
        ReturnType<typeof getDuplicateResearchMatches>
    > | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        const controller = new AbortController();
        getDuplicateResearchMatches(page, {
            researchId,
            signal: controller.signal,
        })
            .then((loaded) => {
                if (!controller.signal.aborted) {
                    setResult(loaded);
                }
            })
            .catch((caught: unknown) => {
                if (!controller.signal.aborted) {
                    setError(
                        apiMessage(
                            caught,
                            'Unable to load duplicate alerts for this record.',
                        ),
                    );
                }
            });

        return () => controller.abort();
    }, [page, researchId, retry]);

    function goToPage(next: number) {
        setResult(null);
        setPage(next);
    }

    return (
        <section aria-label="Potential duplicates" className="space-y-2">
            <h4 className="font-semibold text-slate-900">
                Potential duplicates
            </h4>
            {error ? (
                <div className="flex flex-wrap items-center gap-2">
                    <p role="alert" className="text-xs text-red-700">
                        {error}
                    </p>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => {
                            setError(null);
                            setRetry((attempt) => attempt + 1);
                        }}
                    >
                        Retry alerts
                    </Button>
                </div>
            ) : !result ? (
                <p role="status" className="text-xs text-slate-600">
                    Checking for duplicate alerts…
                </p>
            ) : !result.matches.length ? (
                <p className="text-xs text-slate-600">
                    No unresolved duplicate alerts for this version.
                </p>
            ) : (
                <>
                    <p className="text-xs text-slate-700">
                        {result.pagination.total} unresolved{' '}
                        {result.pagination.total === 1 ? 'alert' : 'alerts'}.
                        Compare the evidence before deciding whether the records
                        are duplicates.
                    </p>
                    <ul className="space-y-2">
                        {result.matches.map((match) => {
                            const selectedIsOriginal =
                                researchId === match.originalResearchId;
                            const title = selectedIsOriginal
                                ? match.matchingTitle
                                : match.originalTitle;
                            const agency = selectedIsOriginal
                                ? match.matchingAgency
                                : match.originalAgency;

                            return (
                                <li key={match.id}>
                                    <details className="rounded-lg border border-amber-200 bg-white">
                                        <summary className="cursor-pointer px-3 py-2 text-xs text-slate-800">
                                            <span className="font-semibold break-words">
                                                {title}
                                            </span>
                                            {' · '}
                                            {agency}
                                            {' · '}
                                            <span className="font-semibold text-amber-900">
                                                {match.similarityScore}/100
                                            </span>
                                        </summary>
                                        <div className="border-t border-amber-100 p-3">
                                            <DuplicateMatchEvidence
                                                match={match}
                                                selectedId={researchId}
                                            />
                                        </div>
                                    </details>
                                </li>
                            );
                        })}
                    </ul>
                    {result.pagination.last_page > 1 && (
                        <nav
                            aria-label="Duplicate evidence pages"
                            className="flex flex-wrap items-center gap-2 text-xs"
                        >
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={result.pagination.current_page === 1}
                                onClick={() =>
                                    goToPage(result.pagination.current_page - 1)
                                }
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
                                onClick={() =>
                                    goToPage(result.pagination.current_page + 1)
                                }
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
