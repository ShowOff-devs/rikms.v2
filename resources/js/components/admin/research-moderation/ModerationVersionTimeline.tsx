type Version = {
    id: number;
    title: string;
    status: string;
    revision_number: number | null;
    parent_id: number | null;
    superseded_by_id: number | null;
    events: { label: string; at: string; actor: string | null }[];
};

export type ResearchVersionTimeline = {
    agency: string | null;
    incomplete: boolean;
    versions: Version[];
};

const dateFormatter = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
});

function versionName(version: Version) {
    return `Version ${version.revision_number ?? 1}`;
}

export function ModerationVersionTimeline({
    timeline,
    selectedId,
}: {
    timeline: ResearchVersionTimeline;
    selectedId: string;
}) {
    const versionsById = new Map(
        timeline.versions.map((version) => [version.id, version]),
    );

    return (
        <section
            aria-label="Provenance and version timeline"
            className="space-y-3"
        >
            <div>
                <h4 className="font-semibold text-slate-900">
                    Provenance &amp; version timeline
                </h4>
                <p className="text-xs text-slate-600">
                    {timeline.agency ?? 'Agency unavailable'} ·{' '}
                    {timeline.versions.length}{' '}
                    {timeline.versions.length === 1 ? 'version' : 'versions'}
                </p>
            </div>
            {timeline.incomplete && (
                <p className="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900">
                    Some version links are unavailable or outside the displayed
                    history.
                </p>
            )}
            <ol className="ml-2 divide-y divide-slate-100 border-l border-slate-300">
                {timeline.versions.map((version) => {
                    const selected = String(version.id) === selectedId;
                    const parent =
                        version.parent_id === null
                            ? undefined
                            : versionsById.get(version.parent_id);
                    const successor =
                        version.superseded_by_id === null
                            ? undefined
                            : versionsById.get(version.superseded_by_id);

                    return (
                        <li key={version.id} className="relative py-2 pl-4">
                            <span
                                aria-hidden="true"
                                className={`absolute top-5 -left-1 size-2 rounded-full ring-2 ring-white ${selected ? 'bg-blue-700' : 'bg-slate-400'}`}
                            />
                            <details open={selected || undefined}>
                                <summary
                                    className={`cursor-pointer rounded-md px-2 py-1.5 text-slate-900 ${selected ? 'bg-blue-50' : ''}`}
                                >
                                    <span className="font-semibold">
                                        {versionName(version)}
                                    </span>
                                    {' · '}
                                    <span className="capitalize">
                                        {version.status.replaceAll('_', ' ')}
                                    </span>
                                    {selected && (
                                        <span className="ml-2 text-xs font-semibold text-blue-800">
                                            Selected version
                                        </span>
                                    )}
                                    <span className="block pl-4 text-xs break-words text-slate-600">
                                        {version.title}
                                    </span>
                                </summary>

                                <div className="space-y-2 px-2 pt-2 text-xs">
                                    {(parent || successor) && (
                                        <p className="flex flex-wrap gap-x-4 gap-y-1 text-slate-700">
                                            {parent && (
                                                <span>
                                                    Based on{' '}
                                                    {versionName(parent)} (#
                                                    {parent.id})
                                                </span>
                                            )}
                                            {successor && (
                                                <span>
                                                    Replaced by{' '}
                                                    {versionName(successor)} (#
                                                    {successor.id})
                                                </span>
                                            )}
                                        </p>
                                    )}
                                    {version.events.length ? (
                                        <ol className="space-y-1">
                                            {version.events.map((event) => (
                                                <li
                                                    key={event.label}
                                                    className="flex flex-wrap items-baseline gap-x-2 gap-y-0.5"
                                                >
                                                    <span className="font-medium text-slate-800">
                                                        {event.label}
                                                    </span>
                                                    <time
                                                        dateTime={event.at}
                                                        className="text-slate-600"
                                                    >
                                                        {dateFormatter.format(
                                                            new Date(event.at),
                                                        )}
                                                    </time>
                                                    {event.actor && (
                                                        <span className="text-slate-600">
                                                            · {event.actor}
                                                        </span>
                                                    )}
                                                </li>
                                            ))}
                                        </ol>
                                    ) : (
                                        <p className="text-slate-600">
                                            No lifecycle timestamps recorded.
                                        </p>
                                    )}
                                    {!selected && (
                                        <div className="flex flex-wrap gap-3">
                                            <a
                                                href={`/admin/research/${version.id}`}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="inline-block font-semibold text-blue-800 underline underline-offset-2"
                                            >
                                                Open version record{' '}
                                                <span className="sr-only">
                                                    (opens in a new tab)
                                                </span>
                                            </a>
                                            <a
                                                href={`/admin/research/${version.id}/version-document`}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="font-semibold text-blue-800 underline underline-offset-2"
                                            >
                                                Open retained PDF
                                                <span className="sr-only">
                                                    {' '}
                                                    (opens in a new tab)
                                                </span>
                                            </a>
                                        </div>
                                    )}
                                </div>
                            </details>
                        </li>
                    );
                })}
            </ol>
        </section>
    );
}
