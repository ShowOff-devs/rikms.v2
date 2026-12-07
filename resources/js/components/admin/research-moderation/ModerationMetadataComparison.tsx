import type { ReactNode } from 'react';
import { compareModerationMetadata } from '@/lib/admin/moderation-metadata-comparison';
import type {
    ExtractedModerationMetadata,
    SubmittedModerationMetadata,
} from '@/lib/admin/moderation-metadata-comparison';

const statuses = {
    match: { label: 'Matches', tone: 'bg-emerald-50 text-emerald-800' },
    different: { label: 'Differs', tone: 'bg-amber-100 text-amber-900' },
    'missing-submitted': {
        label: 'Missing from record',
        tone: 'bg-amber-100 text-amber-900',
    },
    'missing-extraction': {
        label: 'Not extracted',
        tone: 'bg-slate-100 text-slate-700',
    },
    'missing-both': {
        label: 'Missing from both',
        tone: 'bg-amber-100 text-amber-900',
    },
    unavailable: {
        label: 'No comparison',
        tone: 'bg-slate-100 text-slate-700',
    },
};

function MetadataValue({
    value,
    emptyLabel,
}: {
    value: string;
    emptyLabel: string;
}) {
    if (!value) {
        return <span className="text-slate-500">{emptyLabel}</span>;
    }

    if (value.length <= 240) {
        return <span className="break-words whitespace-pre-line">{value}</span>;
    }

    return (
        <details>
            <summary className="cursor-pointer break-words">
                {value.slice(0, 180).trimEnd()}…
                <span className="ml-1 font-medium text-blue-800">
                    Full value
                </span>
            </summary>
            <p className="mt-2 break-words whitespace-pre-line">{value}</p>
        </details>
    );
}

export function ModerationMetadataComparison({
    submitted,
    extracted,
    notice,
}: {
    submitted: SubmittedModerationMetadata;
    extracted: ExtractedModerationMetadata | null;
    notice?: ReactNode;
}) {
    const rows = compareModerationMetadata(submitted, extracted);

    return (
        <section aria-label="Metadata comparison" className="space-y-2">
            <h4 className="font-semibold text-slate-900">
                Metadata comparison
            </h4>
            {notice ?? (
                <p className="text-xs text-slate-600">
                    Check differences against the PDF. Extracted values are AI
                    suggestions.
                </p>
            )}
            <div
                className="overflow-x-auto rounded-lg border border-slate-200"
                tabIndex={0}
                role="region"
                aria-label="Submitted and extracted metadata"
            >
                <table className="w-full min-w-[520px] table-fixed text-left text-xs">
                    <thead className="border-b border-slate-200 bg-slate-50 text-slate-700">
                        <tr>
                            <th scope="col" className="w-[24%] px-3 py-2">
                                Field
                            </th>
                            <th scope="col" className="px-3 py-2">
                                Submitted record
                            </th>
                            <th scope="col" className="px-3 py-2">
                                Extracted from PDF
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {rows.map((row) => {
                            const status = statuses[row.status];

                            return (
                                <tr key={row.label} className="align-top">
                                    <th
                                        scope="row"
                                        className="px-3 py-3 text-slate-900"
                                    >
                                        {row.label}
                                        <span
                                            className={`mt-1 block w-fit rounded px-1.5 py-0.5 font-medium ${status.tone}`}
                                        >
                                            {status.label}
                                        </span>
                                    </th>
                                    <td
                                        className={`px-3 py-3 ${!row.submitted ? 'bg-amber-50' : ''}`}
                                    >
                                        <MetadataValue
                                            value={row.submitted}
                                            emptyLabel="Not provided"
                                        />
                                    </td>
                                    <td
                                        className={`px-3 py-3 ${row.status === 'different' ? 'bg-amber-50' : ''}`}
                                    >
                                        <MetadataValue
                                            value={row.extracted}
                                            emptyLabel={
                                                extracted
                                                    ? 'Not extracted'
                                                    : 'Unavailable'
                                            }
                                        />
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
