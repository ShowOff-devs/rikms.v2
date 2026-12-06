import { assertReportDocumentType } from '@/features/reports/shared/hydration';
import {
    persistReportDraft,
    persistReportSubmission,
} from '@/features/reports/shared/persistence';
import { commonReportRecoveryFields } from '@/features/reports/workflow-definition';
import type { ReportWorkflowDefinition } from '@/features/reports/workflow-definition';
import type { AgencyResearchRecord } from '@/lib/agency/agency-research-service';
import {
    buildReportWorkflowData,
    createInitialReportWorkflowData,
} from '@/lib/upload/report-workflow';
import { hydrateReportWorkflowFromRecord } from '@/lib/upload/services/report-upload-service';
import type {
    PARCorrectiveAction,
    PARIssue,
    ReportWorkflowData,
} from '@/types/upload/reportWorkflow';
import { calculatePARUtilization } from './calculations';
import { asPARWorkflow, mapPARPayload } from './payload';
import { markPARMetadataStale } from './replacement';
import { parStepSchemas } from './schema';

const documentType = 'project-accomplishment' as const;

function requirePAR(data: ReportWorkflowData) {
    return asPARWorkflow(data);
}

function hydrate(
    record: AgencyResearchRecord,
    agencyName?: string,
): ReportWorkflowData {
    assertReportDocumentType(record, documentType);
    const data = hydrateReportWorkflowFromRecord(
        record,
        agencyName,
        documentType,
    );
    const monitoring = record.par_monitoring;
    const mainFiles = (record.files ?? []).filter(
        (file) =>
            file.file_type === documentType &&
            (record.agency_id === undefined ||
                file.agency_id === record.agency_id) &&
            file.mime_type === 'application/pdf' &&
            file.status === 'active' &&
            !file.archived_at &&
            !file.report_highlight_id,
    );
    const mainFile = mainFiles.length === 1 ? mainFiles[0] : undefined;
    const replaced = Boolean(mainFile?.metadata?.par_replacement);
    const manualSource =
        mainFile?.checksum &&
        mainFile.metadata?.par_manual_metadata_checksum === mainFile.checksum &&
        mainFile.metadata.par_manual_metadata_file_id === mainFile.id
            ? { id: String(mainFile.id), checksum: mainFile.checksum }
            : null;
    const performance = new Map(
        (monitoring?.performance_items ?? []).map((item) => [
            String(item.id),
            item,
        ]),
    );

    return {
        ...data,
        details: {
            ...data.details,
            uploadedFileId: mainFile ? String(mainFile.id) : undefined,
            uploadedFileName: mainFile?.original_name,
            uploadedFileSize: mainFile?.size_bytes,
            uploadedFileType: mainFile?.mime_type ?? undefined,
            uploadStatus: mainFile ? 'uploaded' : 'idle',
            parMainPdfCanReplace: Boolean(
                mainFile &&
                !record.superseded_by_id &&
                record.capabilities?.can_update,
            ),
            parPdfWasReplaced: replaced,
            periodStartDate: monitoring?.period_start_date ?? '',
            periodEndDate: monitoring?.period_end_date ?? '',
        },
        aiMetadata: {
            ...(replaced
                ? markPARMetadataStale(data.aiMetadata)
                : data.aiMetadata),
            ...(manualSource
                ? {
                      manualMetadataFileId: manualSource.id,
                      analysisSourceFileId: manualSource.id,
                      analysisSourceChecksum: manualSource.checksum,
                  }
                : {}),
        },
        performance: {
            ...data.performance,
            performanceProjects: data.performance.performanceProjects.map(
                (item) => {
                    const values = performance.get(item.id);

                    return {
                        ...item,
                        cumulativeTargetValue: numberOrNull(
                            values?.cumulative_target_value,
                        ),
                        cumulativeActualValue: numberOrNull(
                            values?.cumulative_actual_value,
                        ),
                        physicalVariance: numberOrNull(
                            values?.physical_variance,
                        ),
                        varianceExplanation: values?.variance_explanation ?? '',
                    };
                },
            ),
        },
        financials: {
            ...data.financials,
            periodAllocatedBudget: numberOrNull(
                monitoring?.period_allotted_budget,
            ),
            periodReleasedAmount: numberOrNull(
                monitoring?.period_released_amount,
            ),
            periodObligatedAmount: numberOrNull(
                monitoring?.period_obligated_amount,
            ),
            periodUsedBudget: numberOrNull(monitoring?.period_utilized_amount),
            periodUtilizationRate: utilizationRate(
                monitoring?.period_released_amount,
                monitoring?.period_utilized_amount,
            ),
        },
        highlights: {
            ...data.highlights,
            issues: (monitoring?.issues ?? []).map((item) => ({
                id: item.id ? String(item.id) : undefined,
                description: item.description ?? '',
                impact: item.impact ?? '',
                status: (item.status === 'monitoring' ||
                item.status === 'resolved'
                    ? item.status
                    : 'open') as PARIssue['status'],
            })),
            correctiveActions: (monitoring?.corrective_actions ?? []).map(
                (item) => ({
                    id: item.id ? String(item.id) : undefined,
                    issueId: item.par_issue_id
                        ? String(item.par_issue_id)
                        : undefined,
                    description: item.description ?? '',
                    owner: item.owner ?? '',
                    dueDate: item.due_date ?? '',
                    status: (item.status === 'in-progress' ||
                    item.status === 'completed' ||
                    item.status === 'deferred'
                        ? item.status
                        : 'planned') as PARCorrectiveAction['status'],
                }),
            ),
            nextPeriodActivities: (
                monitoring?.next_period_activities ?? []
            ).map((item) => ({
                id: item.id ? String(item.id) : undefined,
                activity: item.activity ?? '',
                targetValue: numberOrNull(item.target_value),
                targetUnit: item.target_unit ?? '',
                dueDate: item.due_date ?? '',
            })),
        },
    };
}

function numberOrNull(value: string | number | null | undefined) {
    const number = Number(value);

    return value === null ||
        value === undefined ||
        value === '' ||
        !Number.isFinite(number)
        ? null
        : number;
}

function utilizationRate(
    released: string | number | null | undefined,
    used: string | number | null | undefined,
) {
    const denominator = numberOrNull(released);
    const numerator = numberOrNull(used);

    return calculatePARUtilization(denominator, numerator);
}

function createPARData() {
    const data = createInitialReportWorkflowData(documentType);

    return {
        ...data,
        details: { ...data.details, periodStartDate: '', periodEndDate: '' },
        financials: {
            ...data.financials,
            periodAllocatedBudget: null,
            periodReleasedAmount: null,
            periodObligatedAmount: null,
            periodUsedBudget: null,
            periodUtilizationRate: null,
        },
        highlights: {
            ...data.highlights,
            issues: [],
            correctiveActions: [],
            nextPeriodActivities: [],
        },
    };
}

export const parWorkflow: ReportWorkflowDefinition = {
    documentType,
    reportingPeriods: ['Q1', 'Q2', 'Q3', 'Q4', 'Annual'],
    stepSchemas: parStepSchemas,
    createInitialData: createPARData,
    buildData: (stepData) => {
        const data = buildReportWorkflowData(documentType, stepData);

        return { ...data, documentType, selectedWorkflow: documentType };
    },
    hydrate,
    mapPayload: (data) => mapPARPayload(requirePAR(data)),
    saveDraft: (data, overrides) => {
        const workflow = requirePAR(data);

        return persistReportDraft(
            documentType,
            workflow.details.researchId,
            mapPARPayload(workflow),
            overrides,
        );
    },
    submit: (data, overrides) => {
        const workflow = requirePAR(data);

        return persistReportSubmission(
            documentType,
            workflow.details.researchId,
            mapPARPayload(workflow),
            overrides,
        );
    },
    recovery: {
        documentType,
        documentLabel: 'Project Accomplishment Report',
        fields: {
            ...commonReportRecoveryFields,
            'ai-metadata': ['selectedPublicMetadata'],
            details: [
                ...(commonReportRecoveryFields.details ?? []).filter(
                    (field) => field !== 'reportDescription',
                ),
                'periodStartDate',
                'periodEndDate',
            ],
            financials: [
                ...(commonReportRecoveryFields.financials ?? []),
                'periodAllocatedBudget',
                'periodReleasedAmount',
                'periodObligatedAmount',
                'periodUsedBudget',
                'periodUtilizationRate',
            ],
            highlights: [
                ...(commonReportRecoveryFields.highlights ?? []),
                'issues',
                'correctiveActions',
                'nextPeriodActivities',
            ],
        },
    },
};
