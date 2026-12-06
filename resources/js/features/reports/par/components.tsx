import { Plus, Trash2 } from 'lucide-react';
import ReportDetailsStep from '@/components/upload/reports/ReportDetailsStep';
import ReportFinancialsStep from '@/components/upload/reports/ReportFinancialsStep';
import ReportHighlightsStep from '@/components/upload/reports/ReportHighlightsStep';
import ReportPerformanceStep from '@/components/upload/reports/ReportPerformanceStep';
import ReportReviewStep from '@/components/upload/reports/ReportReviewStep';
import { parIssueLabel } from '@/features/reports/par/validation-feedback';
import type { PARValidationIssue } from '@/features/reports/par/validation-feedback';
import { PARValidationField } from '@/features/reports/par/ValidationFeedback';
import { REPORT_STEP_IDS, formatPeso } from '@/lib/upload/report-workflow';
import type {
    PARCorrectiveAction,
    PARIssue,
    PARNextPeriodActivity,
    ReportDetailsData,
    ReportFinancialsData,
    ReportHighlightsData,
    ReportPerformanceData,
} from '@/types/upload/reportWorkflow';
import type { UploadWizardStepProps } from '@/types/uploadWizard';
import {
    calculatePARPhysicalVariance,
    calculatePARUtilization,
} from './calculations';

const numberOrNull = (value: string) =>
    value.trim() === '' || !Number.isFinite(Number(value))
        ? null
        : Number(value);

const inputClass =
    'mt-2 h-11 w-full rounded-[10px] border border-[#d1d5dc] px-3 text-sm outline-none focus:border-[#1e3a8a] focus:ring-2 focus:ring-[#1e3a8a]/10';
const textareaClass =
    'mt-2 w-full rounded-[10px] border border-[#d1d5dc] px-3 py-2 text-sm outline-none focus:border-[#1e3a8a] focus:ring-2 focus:ring-[#1e3a8a]/10';

export function PARDetailsStep(props: UploadWizardStepProps) {
    const data = props.stepData as ReportDetailsData;
    const update = (values: Partial<ReportDetailsData>) =>
        props.setStepData({ ...data, ...values });

    return (
        <ReportDetailsStep
            {...props}
            additionalContent={
                <section className="rounded-[14px] border border-[#bfdbfe] bg-[#eff6ff] p-4">
                    <h3 className="text-sm font-bold text-[#1e3a8a]">
                        Reporting-period coverage
                    </h3>
                    <p className="mt-1 text-xs text-[#6a7282]">
                        Optional dates describing the exact accomplishment
                        period.
                    </p>
                    <div className="mt-3 grid gap-4 md:grid-cols-2">
                        <label className="text-sm font-semibold text-[#344054]">
                            Period start date
                            <PARValidationField
                                issues={props.parIssues}
                                path="periodStartDate"
                            >
                                <input
                                    type="date"
                                    className={inputClass}
                                    value={data.periodStartDate ?? ''}
                                    onChange={(event) =>
                                        update({
                                            periodStartDate: event.target.value,
                                        })
                                    }
                                />
                            </PARValidationField>
                        </label>
                        <label className="text-sm font-semibold text-[#344054]">
                            Period end date
                            <PARValidationField
                                issues={props.parIssues}
                                path="periodEndDate"
                            >
                                <input
                                    type="date"
                                    className={inputClass}
                                    value={data.periodEndDate ?? ''}
                                    onChange={(event) =>
                                        update({
                                            periodEndDate: event.target.value,
                                        })
                                    }
                                />
                            </PARValidationField>
                        </label>
                    </div>
                </section>
            }
        />
    );
}

export function PARPerformanceStep(props: UploadWizardStepProps) {
    const data = props.stepData as ReportPerformanceData;
    const updateRow = (index: number, values: Record<string, unknown>) => {
        const rows = data.performanceProjects.map((row, rowIndex) => {
            if (rowIndex !== index) {
                return row;
            }

            const next = { ...row, ...values };

            return {
                ...next,
                physicalVariance: calculatePARPhysicalVariance(
                    next.targetNumericValue,
                    next.actualNumericValue,
                ),
            };
        });
        props.setStepData({ ...data, performanceProjects: rows });
    };

    return (
        <ReportPerformanceStep
            {...props}
            additionalContent={
                <section className="mt-5 rounded-[14px] border border-[#bfdbfe] bg-[#f8fbff] p-4">
                    <h3 className="text-sm font-bold text-[#1e3a8a]">
                        Cumulative physical monitoring
                    </h3>
                    <p className="mt-1 text-xs text-[#6a7282]">
                        Period variance is actual minus target. Accomplishment
                        percentages are never capped at 100%.
                    </p>
                    <div className="mt-4 space-y-4">
                        {data.performanceProjects.map((row, index) => (
                            <div
                                key={row.id}
                                className="rounded-[12px] border border-[#e5e7eb] bg-white p-4"
                            >
                                <p className="text-sm font-semibold text-[#101828]">
                                    {row.projectName ||
                                        `Performance row ${index + 1}`}
                                </p>
                                <div className="mt-3 grid gap-3 md:grid-cols-3">
                                    <label className="text-xs font-semibold text-[#344054]">
                                        Cumulative target
                                        <PARValidationField
                                            issues={props.parIssues}
                                            path={`performanceProjects.${index}.cumulativeTargetValue`}
                                        >
                                            <input
                                                type="number"
                                                min={0}
                                                className={inputClass}
                                                value={
                                                    row.cumulativeTargetValue ??
                                                    ''
                                                }
                                                onChange={(e) =>
                                                    updateRow(index, {
                                                        cumulativeTargetValue:
                                                            numberOrNull(
                                                                e.target.value,
                                                            ),
                                                    })
                                                }
                                            />
                                        </PARValidationField>
                                    </label>
                                    <label className="text-xs font-semibold text-[#344054]">
                                        Cumulative accomplishment
                                        <PARValidationField
                                            issues={props.parIssues}
                                            path={`performanceProjects.${index}.cumulativeActualValue`}
                                        >
                                            <input
                                                type="number"
                                                min={0}
                                                className={inputClass}
                                                value={
                                                    row.cumulativeActualValue ??
                                                    ''
                                                }
                                                onChange={(e) =>
                                                    updateRow(index, {
                                                        cumulativeActualValue:
                                                            numberOrNull(
                                                                e.target.value,
                                                            ),
                                                    })
                                                }
                                            />
                                        </PARValidationField>
                                    </label>
                                    <label className="text-xs font-semibold text-[#344054]">
                                        Period variance
                                        <PARValidationField
                                            issues={props.parIssues}
                                            path={`performanceProjects.${index}.physicalVariance`}
                                        >
                                            <input
                                                readOnly
                                                className={`${inputClass} bg-[#f9fafb]`}
                                                value={
                                                    row.physicalVariance ?? ''
                                                }
                                            />
                                        </PARValidationField>
                                    </label>
                                </div>
                                <label className="mt-3 block text-xs font-semibold text-[#344054]">
                                    Variance explanation
                                    <PARValidationField
                                        issues={props.parIssues}
                                        path={`performanceProjects.${index}.varianceExplanation`}
                                    >
                                        <textarea
                                            rows={2}
                                            className={textareaClass}
                                            value={
                                                row.varianceExplanation ?? ''
                                            }
                                            onChange={(e) =>
                                                updateRow(index, {
                                                    varianceExplanation:
                                                        e.target.value,
                                                })
                                            }
                                        />
                                    </PARValidationField>
                                </label>
                            </div>
                        ))}
                    </div>
                </section>
            }
        />
    );
}

export function PARFinancialsStep(props: UploadWizardStepProps) {
    const data = props.stepData as ReportFinancialsData;
    const update = (values: Partial<ReportFinancialsData>) => {
        const next = { ...data, ...values };
        next.periodUtilizationRate = calculatePARUtilization(
            next.periodReleasedAmount ?? null,
            next.periodUsedBudget ?? null,
        );
        props.setStepData(next);
    };
    const fields: Array<[keyof ReportFinancialsData, string]> = [
        ['periodAllocatedBudget', 'Period allotted'],
        ['periodReleasedAmount', 'Period released'],
        ['periodObligatedAmount', 'Period obligated'],
        ['periodUsedBudget', 'Period utilized'],
    ];

    return (
        <ReportFinancialsStep
            {...props}
            additionalContent={
                <section className="rounded-[14px] border border-[#bbf7d0] bg-[#f0fdf4] p-4">
                    <h3 className="text-sm font-bold text-[#008236]">
                        Current-period financial monitoring
                    </h3>
                    <p className="mt-1 text-xs text-[#6a7282]">
                        Utilization uses period released amount as the
                        denominator; zero or missing release produces no rate.
                    </p>
                    <div className="mt-3 grid gap-4 md:grid-cols-2">
                        {fields.map(([field, label]) => (
                            <label
                                key={field}
                                className="text-sm font-semibold text-[#344054]"
                            >
                                {label}
                                <PARValidationField
                                    issues={props.parIssues}
                                    path={field}
                                >
                                    <input
                                        type="number"
                                        min={0}
                                        className={inputClass}
                                        value={
                                            (data[field] as
                                                | number
                                                | null
                                                | undefined) ?? ''
                                        }
                                        onChange={(e) =>
                                            update({
                                                [field]: numberOrNull(
                                                    e.target.value,
                                                ),
                                            })
                                        }
                                    />
                                </PARValidationField>
                            </label>
                        ))}
                    </div>
                    <p className="mt-3 text-sm font-semibold text-[#008236]">
                        Period utilization:{' '}
                        {data.periodUtilizationRate === null ||
                        data.periodUtilizationRate === undefined
                            ? 'Not calculable'
                            : `${data.periodUtilizationRate}%`}
                    </p>
                </section>
            }
        />
    );
}

function collectionId() {
    return (
        globalThis.crypto?.randomUUID?.() ??
        `par-${Date.now()}-${Math.random()}`
    );
}

export function PARHighlightsStep(props: UploadWizardStepProps) {
    const data = props.stepData as ReportHighlightsData;
    const update = (values: Partial<ReportHighlightsData>) =>
        props.setStepData({ ...data, ...values });
    const issues = data.issues ?? [];
    const actions = data.correctiveActions ?? [];
    const plans = data.nextPeriodActivities ?? [];

    return (
        <ReportHighlightsStep
            {...props}
            additionalContent={
                <section className="space-y-4 rounded-[14px] border border-[#fde68a] bg-[#fffbeb] p-4">
                    <h3 className="text-sm font-bold text-[#92400e]">
                        Issues, corrective actions, and next-period plans
                    </h3>
                    <MonitoringList
                        title="Implementation issues"
                        validation={{
                            path: 'issues',
                            inline: ['description', 'impact'],
                            issues: props.parIssues,
                        }}
                        items={issues}
                        onAdd={() =>
                            update({
                                issues: [
                                    ...issues,
                                    {
                                        id: collectionId(),
                                        description: '',
                                        impact: '',
                                        status: 'open',
                                    },
                                ],
                            })
                        }
                        onRemove={(index) =>
                            update({
                                issues: issues.filter((_, i) => i !== index),
                            })
                        }
                    >
                        {(item: PARIssue, index) => (
                            <>
                                <PARValidationField
                                    issues={props.parIssues}
                                    path={`issues.${index}.description`}
                                >
                                    <textarea
                                        className={textareaClass}
                                        rows={2}
                                        placeholder="Issue or implementation challenge"
                                        value={item.description}
                                        onChange={(e) =>
                                            update({
                                                issues: issues.map((row, i) =>
                                                    i === index
                                                        ? {
                                                              ...row,
                                                              description:
                                                                  e.target
                                                                      .value,
                                                          }
                                                        : row,
                                                ),
                                            })
                                        }
                                    />
                                </PARValidationField>
                                <PARValidationField
                                    issues={props.parIssues}
                                    path={`issues.${index}.impact`}
                                >
                                    <input
                                        className={inputClass}
                                        placeholder="Impact (optional)"
                                        value={item.impact}
                                        onChange={(e) =>
                                            update({
                                                issues: issues.map((row, i) =>
                                                    i === index
                                                        ? {
                                                              ...row,
                                                              impact: e.target
                                                                  .value,
                                                          }
                                                        : row,
                                                ),
                                            })
                                        }
                                    />
                                </PARValidationField>
                            </>
                        )}
                    </MonitoringList>
                    <MonitoringList
                        title="Corrective actions"
                        validation={{
                            path: 'correctiveActions',
                            inline: ['description', 'owner', 'dueDate'],
                            issues: props.parIssues,
                        }}
                        items={actions}
                        onAdd={() =>
                            update({
                                correctiveActions: [
                                    ...actions,
                                    {
                                        id: collectionId(),
                                        description: '',
                                        owner: '',
                                        dueDate: '',
                                        status: 'planned',
                                    },
                                ],
                            })
                        }
                        onRemove={(index) =>
                            update({
                                correctiveActions: actions.filter(
                                    (_, i) => i !== index,
                                ),
                            })
                        }
                    >
                        {(item: PARCorrectiveAction, index) => (
                            <div className="grid gap-3 md:grid-cols-2">
                                <PARValidationField
                                    issues={props.parIssues}
                                    path={`correctiveActions.${index}.description`}
                                >
                                    <input
                                        className={inputClass}
                                        placeholder="Corrective action"
                                        value={item.description}
                                        onChange={(e) =>
                                            update({
                                                correctiveActions: actions.map(
                                                    (row, i) =>
                                                        i === index
                                                            ? {
                                                                  ...row,
                                                                  description:
                                                                      e.target
                                                                          .value,
                                                              }
                                                            : row,
                                                ),
                                            })
                                        }
                                    />
                                </PARValidationField>
                                <PARValidationField
                                    issues={props.parIssues}
                                    path={`correctiveActions.${index}.owner`}
                                >
                                    <input
                                        className={inputClass}
                                        placeholder="Responsible owner"
                                        value={item.owner}
                                        onChange={(e) =>
                                            update({
                                                correctiveActions: actions.map(
                                                    (row, i) =>
                                                        i === index
                                                            ? {
                                                                  ...row,
                                                                  owner: e
                                                                      .target
                                                                      .value,
                                                              }
                                                            : row,
                                                ),
                                            })
                                        }
                                    />
                                </PARValidationField>
                                <PARValidationField
                                    issues={props.parIssues}
                                    path={`correctiveActions.${index}.dueDate`}
                                >
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={item.dueDate}
                                        onChange={(e) =>
                                            update({
                                                correctiveActions: actions.map(
                                                    (row, i) =>
                                                        i === index
                                                            ? {
                                                                  ...row,
                                                                  dueDate:
                                                                      e.target
                                                                          .value,
                                                              }
                                                            : row,
                                                ),
                                            })
                                        }
                                    />
                                </PARValidationField>
                            </div>
                        )}
                    </MonitoringList>
                    <MonitoringList
                        title="Next-period activities"
                        validation={{
                            path: 'nextPeriodActivities',
                            inline: [
                                'activity',
                                'targetValue',
                                'targetUnit',
                                'dueDate',
                            ],
                            issues: props.parIssues,
                        }}
                        items={plans}
                        onAdd={() =>
                            update({
                                nextPeriodActivities: [
                                    ...plans,
                                    {
                                        id: collectionId(),
                                        activity: '',
                                        targetValue: null,
                                        targetUnit: '',
                                        dueDate: '',
                                    },
                                ],
                            })
                        }
                        onRemove={(index) =>
                            update({
                                nextPeriodActivities: plans.filter(
                                    (_, i) => i !== index,
                                ),
                            })
                        }
                    >
                        {(item: PARNextPeriodActivity, index) => (
                            <div className="grid gap-3 md:grid-cols-2">
                                <PARValidationField
                                    issues={props.parIssues}
                                    path={`nextPeriodActivities.${index}.activity`}
                                >
                                    <input
                                        className={inputClass}
                                        placeholder="Planned activity"
                                        value={item.activity}
                                        onChange={(e) =>
                                            update({
                                                nextPeriodActivities: plans.map(
                                                    (row, i) =>
                                                        i === index
                                                            ? {
                                                                  ...row,
                                                                  activity:
                                                                      e.target
                                                                          .value,
                                                              }
                                                            : row,
                                                ),
                                            })
                                        }
                                    />
                                </PARValidationField>
                                <PARValidationField
                                    issues={props.parIssues}
                                    path={`nextPeriodActivities.${index}.targetValue`}
                                >
                                    <input
                                        type="number"
                                        min={0}
                                        className={inputClass}
                                        placeholder="Target"
                                        value={item.targetValue ?? ''}
                                        onChange={(e) =>
                                            update({
                                                nextPeriodActivities: plans.map(
                                                    (row, i) =>
                                                        i === index
                                                            ? {
                                                                  ...row,
                                                                  targetValue:
                                                                      numberOrNull(
                                                                          e
                                                                              .target
                                                                              .value,
                                                                      ),
                                                              }
                                                            : row,
                                                ),
                                            })
                                        }
                                    />
                                </PARValidationField>
                                <PARValidationField
                                    issues={props.parIssues}
                                    path={`nextPeriodActivities.${index}.targetUnit`}
                                >
                                    <input
                                        className={inputClass}
                                        placeholder="Target unit"
                                        value={item.targetUnit}
                                        onChange={(e) =>
                                            update({
                                                nextPeriodActivities: plans.map(
                                                    (row, i) =>
                                                        i === index
                                                            ? {
                                                                  ...row,
                                                                  targetUnit:
                                                                      e.target
                                                                          .value,
                                                              }
                                                            : row,
                                                ),
                                            })
                                        }
                                    />
                                </PARValidationField>
                                <PARValidationField
                                    issues={props.parIssues}
                                    path={`nextPeriodActivities.${index}.dueDate`}
                                >
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={item.dueDate}
                                        onChange={(e) =>
                                            update({
                                                nextPeriodActivities: plans.map(
                                                    (row, i) =>
                                                        i === index
                                                            ? {
                                                                  ...row,
                                                                  dueDate:
                                                                      e.target
                                                                          .value,
                                                              }
                                                            : row,
                                                ),
                                            })
                                        }
                                    />
                                </PARValidationField>
                            </div>
                        )}
                    </MonitoringList>
                </section>
            }
        />
    );
}

function MonitoringList<T extends { id?: string }>({
    title,
    items,
    validation,
    onAdd,
    onRemove,
    children,
}: {
    title: string;
    items: T[];
    validation: {
        path: string;
        inline: string[];
        issues?: readonly PARValidationIssue[];
    };
    onAdd: () => void;
    onRemove: (index: number) => void;
    children: (item: T, index: number) => React.ReactNode;
}) {
    return (
        <div className="rounded-[12px] border border-[#e5e7eb] bg-white p-4">
            <div className="flex items-center justify-between">
                <h4 className="text-sm font-semibold text-[#101828]">
                    {title}
                </h4>
                <button
                    type="button"
                    onClick={onAdd}
                    className="inline-flex items-center gap-1 rounded-lg border px-3 py-1.5 text-xs font-semibold"
                >
                    <Plus className="size-3" /> Add
                </button>
            </div>
            <div className="mt-3 space-y-3">
                {items.map((item, index) => (
                    <div
                        key={item.id ?? index}
                        data-validation-field={`${validation.path}.${index}`}
                        tabIndex={-1}
                        className="relative rounded-lg bg-[#f9fafb] p-3 pr-10"
                    >
                        <p className="mb-1 text-xs text-[#6a7282]">
                            Row {index + 1}
                        </p>
                        {children(item, index)}
                        {validation.issues
                            ?.filter((issue) => {
                                const [collection, row, field] =
                                    issue.path.split('.');

                                return (
                                    collection === validation.path &&
                                    row === String(index) &&
                                    !validation.inline.includes(field)
                                );
                            })
                            .map((issue) => (
                                <p
                                    key={`${issue.source}:${issue.stage ?? ''}:${issue.originalPath}`}
                                    className="mt-1 text-xs text-[#b91c1c]"
                                >
                                    {parIssueLabel(issue)}.{' '}
                                    {issue.messages.join(' ')}
                                </p>
                            ))}
                        <button
                            type="button"
                            aria-label={`Remove ${title} item ${index + 1}`}
                            onClick={() => onRemove(index)}
                            className="absolute top-2 right-2 text-[#b91c1c]"
                        >
                            <Trash2 className="size-4" />
                        </button>
                    </div>
                ))}
            </div>
        </div>
    );
}

export function PARReviewStep(props: UploadWizardStepProps) {
    const performance = props.state.stepData[
        REPORT_STEP_IDS.performance
    ] as ReportPerformanceData;
    const financials = props.state.stepData[
        REPORT_STEP_IDS.financials
    ] as ReportFinancialsData;
    const highlights = props.state.stepData[
        REPORT_STEP_IDS.highlights
    ] as ReportHighlightsData;

    return (
        <ReportReviewStep
            {...props}
            additionalSections={
                <section className="rounded-[12px] border border-[#bfdbfe] bg-[#eff6ff] p-4">
                    <h3 className="text-sm font-bold text-[#1e3a8a]">
                        PAR monitoring summary
                    </h3>
                    <div className="mt-3 grid gap-3 text-sm md:grid-cols-2">
                        <p>
                            Performance indicators:{' '}
                            <strong>
                                {performance.performanceProjects.length}
                            </strong>
                        </p>
                        <p>
                            Period utilized:{' '}
                            <strong>
                                {formatPeso(
                                    financials.periodUsedBudget ?? null,
                                )}
                            </strong>
                        </p>
                        <p>
                            Issues:{' '}
                            <strong>{highlights.issues?.length ?? 0}</strong>
                        </p>
                        <p>
                            Next-period activities:{' '}
                            <strong>
                                {highlights.nextPeriodActivities?.length ?? 0}
                            </strong>
                        </p>
                    </div>
                </section>
            }
        />
    );
}
