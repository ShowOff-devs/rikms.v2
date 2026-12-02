import type { PARMonitoringAnalytics } from '@/types/project-report-analytics';

const number = new Intl.NumberFormat();
const currency = new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
    maximumFractionDigits: 2,
});

export function PARMonitoringAnalyticsPanel({
    monitoring,
}: {
    monitoring: PARMonitoringAnalytics;
}) {
    const data = monitoring.par;

    return (
        <section
            aria-labelledby="par-monitoring-analytics-title"
            className="space-y-5 rounded-[14px] border border-[#e5e7eb] bg-white p-5 shadow-sm"
        >
            <div>
                <h3
                    id="par-monitoring-analytics-title"
                    className="text-base font-bold text-[#0f172a]"
                >
                    PAR Periodic Monitoring
                </h3>
                <p className="mt-1 text-sm text-[#64748b]">
                    Period figures are aggregated separately. Cumulative
                    financials use only the latest associated PAR per project.
                    Physical indicators are grouped by unit and are never mixed
                    into one percentage.
                </p>
            </div>

            {data.cumulative_selection.missing_financial_as_of_date > 0 ||
            data.cumulative_selection.financial_as_of_outside_period > 0 ||
            data.cumulative_selection.same_project_period_candidate_groups >
                0 ? (
                <div
                    role="status"
                    className="rounded-lg border border-[#fcd34d] bg-[#fffbeb] p-4 text-sm text-[#78350f]"
                >
                    Cumulative selection needs review:{' '}
                    {data.cumulative_selection.missing_financial_as_of_date}{' '}
                    report(s) lack a financial as-of date,{' '}
                    {data.cumulative_selection.financial_as_of_outside_period}{' '}
                    have an as-of date outside their reporting period, and{' '}
                    {
                        data.cumulative_selection
                            .same_project_period_candidate_groups
                    }{' '}
                    project-period group(s) contain multiple candidates.
                    Workflow status is not ranked automatically; use the
                    workflow filter for an approved-only or submitted-only view.
                </div>
            ) : null}

            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-6">
                <Metric
                    label="Logical PARs"
                    value={data.logical_report_count}
                />
                <Metric
                    label="Projects"
                    value={monitoring.counting.logical_project_count}
                />
                <Metric
                    label="Unresolved issues"
                    value={data.issues.unresolved}
                />
                <Metric
                    label="Overdue actions"
                    value={data.corrective_actions.overdue}
                />
                <Metric
                    label="Next-period activities"
                    value={data.next_period_activities.total}
                />
                <Metric
                    label="Legacy unassociated"
                    value={monitoring.counting.legacy_unassociated_report_count}
                />
            </div>

            <div className="grid gap-5 xl:grid-cols-2">
                <FinancialBlock
                    title="Period financials"
                    values={data.period_financial}
                />
                <FinancialBlock
                    title="Latest cumulative financials by project"
                    values={data.cumulative_financial_latest_by_project}
                />
            </div>

            <div className="overflow-x-auto">
                <table className="w-full min-w-[640px] text-left text-sm">
                    <caption className="mb-2 text-left font-semibold text-[#0f172a]">
                        Physical indicators by compatible unit
                    </caption>
                    <thead className="border-b text-xs text-[#64748b] uppercase">
                        <tr>
                            <th className="px-3 py-2">Unit</th>
                            <th className="px-3 py-2">Indicators</th>
                            <th className="px-3 py-2">Target</th>
                            <th className="px-3 py-2">Actual</th>
                            <th className="px-3 py-2">Variance</th>
                            <th className="px-3 py-2">Accomplishment</th>
                        </tr>
                    </thead>
                    <tbody>
                        {data.physical_by_unit.map((row) => (
                            <tr
                                key={row.unit}
                                className="border-b last:border-0"
                            >
                                <td className="px-3 py-3 font-medium">
                                    {row.unit}
                                </td>
                                <td className="px-3 py-3">
                                    {number.format(row.indicator_count)}
                                </td>
                                <td className="px-3 py-3">{row.target}</td>
                                <td className="px-3 py-3">{row.actual}</td>
                                <td className="px-3 py-3">{row.variance}</td>
                                <td className="px-3 py-3">
                                    {row.accomplishment_percentage === null
                                        ? 'Not available'
                                        : `${row.accomplishment_percentage}%`}
                                </td>
                            </tr>
                        ))}
                        {data.physical_by_unit.length === 0 ? (
                            <tr>
                                <td
                                    colSpan={6}
                                    className="px-3 py-6 text-center text-[#64748b]"
                                >
                                    No PAR physical indicators match the current
                                    filters.
                                </td>
                            </tr>
                        ) : null}
                    </tbody>
                </table>
            </div>

            <div className="grid gap-5 xl:grid-cols-3">
                <Breakdown
                    title="Issues by status"
                    rows={data.issues.by_status}
                    empty="No issues match the current filters."
                />
                <Breakdown
                    title="Corrective actions by status"
                    rows={data.corrective_actions.by_status}
                    empty="No corrective actions match the current filters."
                />
                <div className="rounded-lg border border-[#e5e7eb] p-4">
                    <h4 className="font-semibold text-[#0f172a]">
                        Actions by owner
                    </h4>
                    <ul className="mt-3 space-y-2 text-sm">
                        {data.corrective_actions.by_owner.map((row) => (
                            <li
                                key={row.owner}
                                className="flex justify-between gap-3"
                            >
                                <span>{row.owner}</span>
                                <span className="text-[#64748b]">
                                    {row.count} total · {row.overdue} overdue
                                </span>
                            </li>
                        ))}
                        {data.corrective_actions.by_owner.length === 0 ? (
                            <li className="text-[#64748b]">
                                No owners reported.
                            </li>
                        ) : null}
                    </ul>
                </div>
            </div>

            <div className="grid gap-5 xl:grid-cols-2">
                <div className="rounded-lg border border-[#e5e7eb] p-4">
                    <h4 className="font-semibold text-[#0f172a]">
                        PARs by reporting period
                    </h4>
                    <ul className="mt-3 space-y-2 text-sm">
                        {data.by_reporting_year_period.map((row) => (
                            <li
                                key={`${row.reporting_year ?? 'unknown'}-${row.reporting_period}`}
                                className="flex justify-between gap-3"
                            >
                                <span>
                                    {row.reporting_year ?? 'Unknown year'} ·{' '}
                                    {row.reporting_period}
                                </span>
                                <span>{number.format(row.count)}</span>
                            </li>
                        ))}
                    </ul>
                </div>
                <div className="rounded-lg border border-[#e5e7eb] p-4">
                    <h4 className="font-semibold text-[#0f172a]">
                        Next-period targets by unit
                    </h4>
                    <ul className="mt-3 space-y-2 text-sm">
                        {data.next_period_activities.targets_by_unit.map(
                            (row) => (
                                <li
                                    key={row.unit}
                                    className="flex justify-between gap-3"
                                >
                                    <span>{row.unit}</span>
                                    <span>{row.target}</span>
                                </li>
                            ),
                        )}
                        {data.next_period_activities.targets_by_unit.length ===
                        0 ? (
                            <li className="text-[#64748b]">
                                No numeric targets reported.
                            </li>
                        ) : null}
                    </ul>
                </div>
            </div>

            <div className="overflow-x-auto">
                <table className="w-full min-w-[640px] text-left text-sm">
                    <caption className="mb-2 text-left font-semibold text-[#0f172a]">
                        Associated project reporting history
                    </caption>
                    <thead className="border-b text-xs text-[#64748b] uppercase">
                        <tr>
                            <th className="px-3 py-2">Project</th>
                            <th className="px-3 py-2">Logical reports</th>
                            <th className="px-3 py-2">Reporting periods</th>
                        </tr>
                    </thead>
                    <tbody>
                        {data.project_reporting_history.map((project) => (
                            <tr
                                key={project.project_id}
                                className="border-b last:border-0"
                            >
                                <td className="px-3 py-3">
                                    <span className="font-medium">
                                        {project.project_title}
                                    </span>
                                    {project.project_code ? (
                                        <span className="ml-2 text-[#64748b]">
                                            {project.project_code}
                                        </span>
                                    ) : null}
                                </td>
                                <td className="px-3 py-3">
                                    {number.format(
                                        project.logical_report_count,
                                    )}
                                </td>
                                <td className="px-3 py-3 text-[#64748b]">
                                    {project.periods
                                        .map(
                                            (period) =>
                                                `${period.reporting_year ?? 'Unknown'} ${period.reporting_period ?? 'Unspecified'}`,
                                        )
                                        .join(', ')}
                                </td>
                            </tr>
                        ))}
                        {data.project_reporting_history.length === 0 ? (
                            <tr>
                                <td
                                    colSpan={3}
                                    className="px-3 py-6 text-center text-[#64748b]"
                                >
                                    No associated projects match the current
                                    filters.
                                </td>
                            </tr>
                        ) : null}
                    </tbody>
                </table>
                {data.project_reporting_history_meta.truncated ? (
                    <p role="status" className="mt-3 text-sm text-[#64748b]">
                        Showing{' '}
                        {number.format(
                            data.project_reporting_history_meta.returned,
                        )}{' '}
                        of{' '}
                        {number.format(
                            data.project_reporting_history_meta.total,
                        )}{' '}
                        associated projects. Refine the filters to review
                        projects outside this overview limit.
                    </p>
                ) : null}
            </div>
        </section>
    );
}

function Breakdown({
    title,
    rows,
    empty,
}: {
    title: string;
    rows: Array<{ status: string; count: number }>;
    empty: string;
}) {
    return (
        <div className="rounded-lg border border-[#e5e7eb] p-4">
            <h4 className="font-semibold text-[#0f172a]">{title}</h4>
            <ul className="mt-3 space-y-2 text-sm">
                {rows.map((row) => (
                    <li key={row.status} className="flex justify-between gap-3">
                        <span>{row.status}</span>
                        <span>{number.format(row.count)}</span>
                    </li>
                ))}
                {rows.length === 0 ? (
                    <li className="text-[#64748b]">{empty}</li>
                ) : null}
            </ul>
        </div>
    );
}

function Metric({ label, value }: { label: string; value: number }) {
    return (
        <div className="rounded-lg border border-[#e5e7eb] bg-[#f8fafc] p-4">
            <p className="text-xs font-medium text-[#64748b] uppercase">
                {label}
            </p>
            <p className="mt-2 text-2xl font-bold text-[#0f172a]">
                {number.format(value)}
            </p>
        </div>
    );
}

function FinancialBlock({
    title,
    values,
}: {
    title: string;
    values: PARMonitoringAnalytics['par']['period_financial'];
}) {
    return (
        <div className="rounded-lg border border-[#e5e7eb] p-4">
            <h4 className="font-semibold text-[#0f172a]">{title}</h4>
            <dl className="mt-3 grid grid-cols-2 gap-3 text-sm">
                <Value
                    label="Allotted"
                    value={currency.format(Number(values.allotted_amount))}
                />
                <Value
                    label="Released"
                    value={currency.format(Number(values.released_amount))}
                />
                <Value
                    label="Obligated"
                    value={currency.format(Number(values.obligated_amount))}
                />
                <Value
                    label="Utilized"
                    value={currency.format(Number(values.utilized_amount))}
                />
                <Value
                    label="Utilization of released funds"
                    value={
                        values.utilization_percentage === null
                            ? 'Not available'
                            : `${values.utilization_percentage}%`
                    }
                />
                <Value
                    label="Reports with data"
                    value={number.format(values.reports_with_data)}
                />
            </dl>
        </div>
    );
}

function Value({ label, value }: { label: string; value: string }) {
    return (
        <div>
            <dt className="text-[#64748b]">{label}</dt>
            <dd className="font-semibold text-[#0f172a]">{value}</dd>
        </div>
    );
}
