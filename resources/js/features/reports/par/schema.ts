import { z } from 'zod';
import {
    createReportDetailsSchema,
    sharedReportStepSchemas,
    reportMetadataSchema,
} from '@/lib/upload/validation';

const details = createReportDetailsSchema(
    z.enum(['Q1', 'Q2', 'Q3', 'Q4', 'Annual'], {
        message: 'Choose Q1, Q2, Q3, Q4, or Annual.',
    }),
).and(
    z.object({
        periodStartDate: z.string().optional(),
        periodEndDate: z.string().optional(),
    }),
);

const performance = sharedReportStepSchemas.performance
    .and(
        z.object({
            performanceProjects: z.array(
                z
                    .object({
                        cumulativeTargetValue: z
                            .number()
                            .min(0)
                            .nullable()
                            .optional(),
                        cumulativeActualValue: z
                            .number()
                            .min(0)
                            .nullable()
                            .optional(),
                        physicalVariance: z.number().nullable().optional(),
                        varianceExplanation: z.string().max(5000).optional(),
                    })
                    .passthrough(),
            ),
        }),
    )
    .superRefine((value, context) => {
        value.performanceProjects.forEach((item, index) => {
            const monitoring = item as typeof item & {
                cumulativeTargetValue?: number | null;
                cumulativeActualValue?: number | null;
                varianceExplanation?: string;
            };
            const hasCumulative =
                monitoring.cumulativeTargetValue != null ||
                monitoring.cumulativeActualValue != null;

            if (hasCumulative) {
                for (const [key, message] of [
                    ['cumulativeTargetValue', 'Enter the cumulative target.'],
                    [
                        'cumulativeActualValue',
                        'Enter the cumulative accomplishment.',
                    ],
                ] as const) {
                    if (monitoring[key] == null) {
                        context.addIssue({
                            code: 'custom',
                            path: ['performanceProjects', index, key],
                            message,
                        });
                    }
                }
            }

            if (
                hasCumulative &&
                item.targetNumericValue !== item.actualNumericValue &&
                !monitoring.varianceExplanation?.trim()
            ) {
                context.addIssue({
                    code: 'custom',
                    path: ['performanceProjects', index, 'varianceExplanation'],
                    message: 'Explain the target-versus-actual variance.',
                });
            }
        });
    });

const financials = sharedReportStepSchemas.financials.and(
    z
        .object({
            periodAllocatedBudget: z.number().min(0).nullable().optional(),
            periodReleasedAmount: z.number().min(0).nullable().optional(),
            periodObligatedAmount: z.number().min(0).nullable().optional(),
            periodUsedBudget: z.number().min(0).nullable().optional(),
            periodUtilizationRate: z.number().nullable(),
        })
        .superRefine((value, context) => {
            const fields = [
                'periodAllocatedBudget',
                'periodReleasedAmount',
                'periodObligatedAmount',
                'periodUsedBudget',
            ] as const;
            const populated = fields.filter(
                (field) => value[field] != null,
            ).length;

            if (populated > 0 && populated < fields.length) {
                for (const field of fields.filter(
                    (key) => value[key] == null,
                )) {
                    context.addIssue({
                        code: 'custom',
                        path: [field],
                        message:
                            'Enter this period amount, or leave all period amounts blank.',
                    });
                }

                return;
            }

            if (populated === 0) {
                return;
            }

            if (
                (value.periodReleasedAmount ?? 0) >
                (value.periodAllocatedBudget ?? 0)
            ) {
                context.addIssue({
                    code: 'custom',
                    path: ['periodReleasedAmount'],
                    message:
                        'Period released amount cannot exceed period allotment.',
                });
            }

            if (
                (value.periodObligatedAmount ?? 0) >
                (value.periodAllocatedBudget ?? 0)
            ) {
                context.addIssue({
                    code: 'custom',
                    path: ['periodObligatedAmount'],
                    message:
                        'Period obligated amount cannot exceed period allotment.',
                });
            }

            if (
                (value.periodUsedBudget ?? 0) >
                    (value.periodReleasedAmount ?? 0) ||
                (value.periodUsedBudget ?? 0) >
                    (value.periodAllocatedBudget ?? 0)
            ) {
                context.addIssue({
                    code: 'custom',
                    path: ['periodUsedBudget'],
                    message:
                        'Period utilization cannot exceed period released or allotted amounts.',
                });
            }
        }),
);

const highlights = sharedReportStepSchemas.highlights.and(
    z.object({
        issues: z.array(
            z.object({
                id: z.string().optional(),
                description: z
                    .string()
                    .trim()
                    .min(1, 'Describe the implementation issue.'),
                impact: z.string(),
                status: z.enum(['open', 'monitoring', 'resolved']),
            }),
        ),
        correctiveActions: z.array(
            z.object({
                id: z.string().optional(),
                issueId: z.string().optional(),
                description: z
                    .string()
                    .trim()
                    .min(1, 'Describe the corrective action.'),
                owner: z
                    .string()
                    .trim()
                    .min(1, 'Enter the responsible person.'),
                dueDate: z.string(),
                status: z.enum([
                    'planned',
                    'in-progress',
                    'completed',
                    'deferred',
                ]),
            }),
        ),
        nextPeriodActivities: z.array(
            z.object({
                id: z.string().optional(),
                activity: z
                    .string()
                    .trim()
                    .min(1, 'Describe the planned activity.'),
                targetValue: z.number().min(0).nullable(),
                targetUnit: z.string(),
                dueDate: z.string(),
            }),
        ),
    }),
);

export const parStepSchemas = {
    docType: z.object({
        documentType: z.literal('project-accomplishment'),
        selectedWorkflow: z.literal('project-accomplishment'),
    }),
    details,
    ...sharedReportStepSchemas,
    aiMetadata: reportMetadataSchema(true).and(
        z
            .object({
                analysisSourceFileId: z
                    .string()
                    .regex(/^[1-9]\d*$/)
                    .optional(),
                analysisSourceChecksum: z
                    .string()
                    .regex(/^[a-f0-9]{64}$/i)
                    .optional(),
                aiAnalysisCompleted: z.boolean(),
            })
            .superRefine((value, context) => {
                if (
                    value.aiAnalysisCompleted &&
                    (!value.analysisSourceFileId ||
                        !value.analysisSourceChecksum)
                ) {
                    context.addIssue({
                        code: 'custom',
                        path: ['extractionStatus'],
                        message:
                            'Verify AI extraction for the current PDF before continuing.',
                    });
                }
            }),
    ),
    performance,
    financials,
    highlights,
};
