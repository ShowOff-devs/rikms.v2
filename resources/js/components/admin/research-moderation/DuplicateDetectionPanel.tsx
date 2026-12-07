import { GitCompareArrows } from 'lucide-react';
import { Button } from '@/components/ui/button';
import type { DuplicateResearchMatch } from '@/types/research-moderation';

type DuplicateDetectionPanelProps = {
    matches: DuplicateResearchMatch[];
    pagination: { current_page: number; last_page: number; total: number };
    isLoading: boolean;
    error: string | null;
    onRetry: () => void;
    onPageChange: (page: number) => void;
    onViewComparison: (match: DuplicateResearchMatch) => void;
    onFlagForReview: (match: DuplicateResearchMatch) => void;
};

export function DuplicateDetectionPanel({
    matches,
    pagination,
    isLoading,
    error,
    onRetry,
    onPageChange,
    onViewComparison,
    onFlagForReview,
}: DuplicateDetectionPanelProps) {
    const { current_page: page, last_page: lastPage, total } = pagination;

    return (
        <section className="overflow-hidden rounded-xl border border-slate-200 bg-white">
            <header className="flex items-center gap-3 border-b border-slate-100 px-6 py-4">
                <GitCompareArrows
                    className="size-5 text-amber-700"
                    aria-hidden="true"
                />
                <div>
                    <h2 className="text-sm font-bold text-slate-900">
                        Duplicate Research Alerts
                    </h2>
                    <p className="text-xs text-slate-600">
                        {isLoading || error
                            ? 'Compare potential matches'
                            : `${total} pending ${total === 1 ? 'pair' : 'pairs'}`}
                    </p>
                </div>
            </header>

            {isLoading ? (
                <p role="status" className="px-6 py-5 text-sm text-slate-600">
                    Loading duplicate alerts…
                </p>
            ) : error ? (
                <div className="space-y-2 px-6 py-5">
                    <p role="alert" className="text-sm text-red-700">
                        {error}
                    </p>
                    <Button type="button" variant="outline" onClick={onRetry}>
                        Retry alerts
                    </Button>
                </div>
            ) : matches.length === 0 ? (
                <p className="px-6 py-5 text-sm text-slate-600">
                    No duplicate matches are queued for review.
                </p>
            ) : (
                <>
                    <ul className="divide-y divide-slate-100">
                        {matches.map((match) => (
                            <li
                                key={match.id}
                                className="grid gap-4 px-6 py-4 lg:grid-cols-[1fr_1fr_auto] lg:items-center"
                            >
                                <div className="min-w-0">
                                    <p className="text-xs text-slate-600">
                                        Original · {match.originalAgency} ·{' '}
                                        {match.originalStatus.replaceAll(
                                            '_',
                                            ' ',
                                        )}
                                    </p>
                                    <p className="text-sm font-medium break-words text-slate-900">
                                        {match.originalTitle}
                                    </p>
                                </div>
                                <div className="min-w-0">
                                    <p className="text-xs text-slate-600">
                                        Matching · {match.matchingAgency} ·{' '}
                                        {match.matchingStatus.replaceAll(
                                            '_',
                                            ' ',
                                        )}
                                    </p>
                                    <p className="text-sm font-medium break-words text-slate-900">
                                        {match.matchingTitle}
                                    </p>
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="text-xs font-semibold text-amber-800">
                                        {match.similarityScore}% similarity
                                    </span>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        onClick={() => onViewComparison(match)}
                                    >
                                        Compare
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        onClick={() => onFlagForReview(match)}
                                    >
                                        Flag for Review
                                    </Button>
                                </div>
                            </li>
                        ))}
                    </ul>
                    {lastPage > 1 && (
                        <nav
                            aria-label="Duplicate alert pages"
                            className="flex flex-wrap items-center gap-3 border-t px-6 py-3"
                        >
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={page === 1}
                                onClick={() => onPageChange(page - 1)}
                            >
                                Previous
                            </Button>
                            <span className="text-sm text-slate-600">
                                Page {page} of {lastPage}
                            </span>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={page === lastPage}
                                onClick={() => onPageChange(page + 1)}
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
