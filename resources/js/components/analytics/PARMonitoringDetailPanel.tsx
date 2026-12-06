import type { ReactNode } from 'react';
import type { ProjectReportAnalyticsDetail } from '@/types/project-report-analytics';

const currency = new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
    maximumFractionDigits: 2,
});

export function PARMonitoringDetailPanel({
    monitoring,
}: {
    monitoring: NonNullable<ProjectReportAnalyticsDetail['par_monitoring']>;
}) {
    return (
        <section
            aria-labelledby="par-monitoring-detail-title"
            className="space-y-5 rounded-[14px] border border-[#e5e7eb] bg-white p-5 shadow-sm"
        >
            <div>
                <h2
                    id="par-monitoring-detail-title"
                    className="font-bold text-[#1e2939]"
                >
                    PAR Monitoring Detail
                </h2>
                <p className="mt-1 text-sm text-[#6a7282]">
                    Period and cumulative values are shown separately.
                    Utilization uses released funds as the denominator.
                </p>
            </div>

            <div className="grid gap-4 xl:grid-cols-2">
                <Financial
                    title="Reporting period"
                    values={monitoring.period_financial}
                />
                <Financial
                    title="Cumulative"
                    values={monitoring.cumulative_financial}
                />
            </div>

            <div className="grid gap-5 xl:grid-cols-3">
                <ListBlock title="Issues" empty="No issues reported.">
                    {monitoring.issues.map((issue) => (
                        <li key={issue.id} className="rounded-lg border p-3">
                            <p className="font-medium text-[#1e2939]">
                                {issue.description}
                            </p>
                            <p className="mt-1 text-xs text-[#6a7282]">
                                {issue.status} · Impact:{' '}
                                {issue.impact || 'Not reported'}
                            </p>
                        </li>
                    ))}
                </ListBlock>
                <ListBlock
                    title="Corrective actions"
                    empty="No corrective actions reported."
                >
                    {monitoring.corrective_actions.map((action) => (
                        <li key={action.id} className="rounded-lg border p-3">
                            <p className="font-medium text-[#1e2939]">
                                {action.description}
                            </p>
                            <p className="mt-1 text-xs text-[#6a7282]">
                                {action.status} · {action.owner || 'Unassigned'}{' '}
                                · Due {action.due_date || 'not reported'}
                                {action.is_overdue ? ' · Overdue' : ''}
                            </p>
                        </li>
                    ))}
                </ListBlock>
                <ListBlock
                    title="Next-period activities"
                    empty="No activities reported."
                >
                    {monitoring.next_period_activities.map((activity) => (
                        <li key={activity.id} className="rounded-lg border p-3">
                            <p className="font-medium text-[#1e2939]">
                                {activity.activity}
                            </p>
                            <p className="mt-1 text-xs text-[#6a7282]">
                                Target:{' '}
                                {activity.target_value ?? 'Not reported'}{' '}
                                {activity.target_unit ?? ''} · Due{' '}
                                {activity.due_date || 'not reported'}
                            </p>
                        </li>
                    ))}
                </ListBlock>
            </div>
        </section>
    );
}

function Financial({
    title,
    values,
}: {
    title: string;
    values: NonNullable<
        ProjectReportAnalyticsDetail['par_monitoring']
    >['period_financial'];
}) {
    return (
        <div className="rounded-lg border p-4">
            <h3 className="font-semibold text-[#1e2939]">{title} financials</h3>
            <dl className="mt-3 grid grid-cols-2 gap-3 text-sm">
                <Value label="Allotted" value={money(values.allotted_amount)} />
                <Value label="Released" value={money(values.released_amount)} />
                <Value
                    label="Obligated"
                    value={money(values.obligated_amount)}
                />
                <Value label="Utilized" value={money(values.utilized_amount)} />
                <Value
                    label="Utilization of release"
                    value={
                        values.utilization_percentage === null
                            ? 'Not available'
                            : `${values.utilization_percentage}%`
                    }
                />
            </dl>
        </div>
    );
}

function ListBlock({
    title,
    empty,
    children,
}: {
    title: string;
    empty: string;
    children: ReactNode;
}) {
    const items = Array.isArray(children) ? children : [children];

    return (
        <div>
            <h3 className="font-semibold text-[#1e2939]">{title}</h3>
            <ul className="mt-3 space-y-2">
                {items.length > 0 ? (
                    items
                ) : (
                    <li className="text-sm text-[#6a7282]">{empty}</li>
                )}
            </ul>
        </div>
    );
}

function Value({ label, value }: { label: string; value: string }) {
    return (
        <div>
            <dt className="text-[#6a7282]">{label}</dt>
            <dd className="font-semibold text-[#1e2939]">{value}</dd>
        </div>
    );
}

function money(value: string | null): string {
    return value === null ? 'Not reported' : currency.format(Number(value));
}
