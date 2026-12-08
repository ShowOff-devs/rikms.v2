import { Fragment } from 'react';
import type { DuplicateResearchMatch } from '@/types/research-moderation';

const highlight = 'rounded bg-amber-200 px-0.5 text-amber-950';

function normalizedKey(value: string): string {
    return value
        .normalize('NFC')
        .toLowerCase()
        .replace(/[^\p{L}\p{N}\p{M}]+/gu, ' ')
        .trim();
}

function ComparisonCard({
    label,
    researchId,
    title,
    agency,
    status,
    authors = [],
    year,
    abstract,
    otherTitle,
    signals,
}: {
    label: string;
    researchId: string;
    title: string;
    agency: string;
    status: string;
    authors?: string[];
    year?: number;
    abstract?: string;
    otherTitle: string;
    signals?: DuplicateResearchMatch['signals'];
}) {
    const words = new Set(normalizedKey(otherTitle).split(' '));
    const authorKeys = new Set(signals?.sharedAuthorKeys ?? []);

    return (
        <article className="min-w-0 rounded-lg border border-slate-200 bg-slate-50 p-3">
            <p className="text-xs font-medium text-slate-600">{label}</p>
            <h5 className="mt-1 text-sm font-semibold break-words text-slate-900">
                <a
                    href={`/admin/research/${researchId}`}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="underline underline-offset-2"
                >
                    {signals?.exactTitle ? (
                        <mark className={highlight}>{title}</mark>
                    ) : signals ? (
                        title
                            .split(/([\p{L}\p{N}\p{M}]+)/u)
                            .map((part, index) => {
                                const key = normalizedKey(part);

                                return (key.length > 2 ||
                                    /\P{ASCII}/u.test(key)) &&
                                    words.has(key) ? (
                                    <mark key={index} className={highlight}>
                                        {part}
                                    </mark>
                                ) : (
                                    part
                                );
                            })
                    ) : (
                        title
                    )}
                    <span className="sr-only"> (opens in a new tab)</span>
                </a>
            </h5>
            <dl className="mt-3 grid gap-2 text-xs text-slate-700">
                <div>
                    <dt className="font-medium">Agency and status</dt>
                    <dd>
                        {agency} ·{' '}
                        <span className="capitalize">
                            {status.replaceAll('_', ' ')}
                        </span>
                    </dd>
                </div>
                <div>
                    <dt className="font-medium">Authors</dt>
                    <dd>
                        {authors.length
                            ? authors.map((author, index) => (
                                  <Fragment key={index}>
                                      {index > 0 && ', '}
                                      {authorKeys.has(normalizedKey(author)) ? (
                                          <mark className={highlight}>
                                              {author}
                                          </mark>
                                      ) : (
                                          author
                                      )}
                                  </Fragment>
                              ))
                            : 'Not provided'}
                    </dd>
                </div>
                <div>
                    <dt className="font-medium">Publication year</dt>
                    <dd>
                        {signals?.sameYear ? (
                            <mark className={highlight}>{year}</mark>
                        ) : (
                            (year ?? 'Not provided')
                        )}
                    </dd>
                </div>
            </dl>
            <details className="mt-3 text-xs">
                <summary className="cursor-pointer font-medium">
                    Abstract
                </summary>
                <p className="mt-1 break-words whitespace-pre-line">
                    {abstract || 'No abstract provided.'}
                </p>
            </details>
        </article>
    );
}

export function DuplicateMatchEvidence({
    match,
    selectedId,
}: {
    match: DuplicateResearchMatch;
    selectedId?: string;
}) {
    const { signals } = match;

    return (
        <div className="space-y-3">
            <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950">
                <p className="font-semibold">
                    {match.similarityScore}/100 similarity score
                </p>
                {signals ? (
                    <>
                        <ul
                            aria-label="Score contributions"
                            className="mt-1 flex flex-wrap gap-x-4 gap-y-1"
                        >
                            <li>
                                {signals.exactTitle
                                    ? 'Exact normalized title'
                                    : `Title similarity ${signals.titleSimilarity}%`}{' '}
                                · {signals.titlePoints} points
                            </li>
                            <li>
                                {signals.sharedAuthorKeys.length
                                    ? 'Shared authors'
                                    : 'No shared authors'}{' '}
                                · {signals.sharedAuthorKeys.length ? '+5' : '0'}
                            </li>
                            <li>
                                {signals.sameYear
                                    ? 'Same year'
                                    : 'No shared year'}{' '}
                                · {signals.sameYear ? '+5' : '0'}
                            </li>
                        </ul>
                        <p className="mt-2">
                            Highlights show shared title words, authors, and
                            year where present. Abstracts are available for
                            manual comparison.
                        </p>
                    </>
                ) : (
                    match.matchReason && <p>{match.matchReason}</p>
                )}
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                <ComparisonCard
                    label={
                        selectedId === match.originalResearchId
                            ? 'Selected record · Original'
                            : 'Original research'
                    }
                    researchId={match.originalResearchId}
                    title={match.originalTitle}
                    otherTitle={match.matchingTitle}
                    agency={match.originalAgency}
                    status={match.originalStatus}
                    authors={match.originalAuthors}
                    year={match.originalYear}
                    abstract={match.originalAbstract}
                    signals={signals}
                />
                <ComparisonCard
                    label={
                        selectedId === match.matchingResearchId
                            ? 'Selected record · Match'
                            : 'Matching research'
                    }
                    researchId={match.matchingResearchId}
                    title={match.matchingTitle}
                    otherTitle={match.originalTitle}
                    agency={match.matchingAgency}
                    status={match.matchingStatus}
                    authors={match.matchingAuthors}
                    year={match.matchingYear}
                    abstract={match.matchingAbstract}
                    signals={signals}
                />
            </div>
        </div>
    );
}
