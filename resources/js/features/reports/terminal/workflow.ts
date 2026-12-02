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
import type { ReportWorkflowData } from '@/types/upload/reportWorkflow';
import { asTerminalReportWorkflow, mapTerminalReportPayload } from './payload';
import { terminalReportStepSchemas } from './schema';

const documentType = 'terminal-report' as const;

function requireTerminalReport(data: ReportWorkflowData) {
    return asTerminalReportWorkflow(data);
}

function hydrate(record: AgencyResearchRecord, agencyName?: string) {
    assertReportDocumentType(record, documentType);

    return hydrateReportWorkflowFromRecord(record, agencyName, documentType);
}

export const terminalReportWorkflow: ReportWorkflowDefinition = {
    documentType,
    reportingPeriods: ['Final'],
    stepSchemas: terminalReportStepSchemas,
    createInitialData: () => createInitialReportWorkflowData(documentType),
    buildData: (stepData) => {
        const data = buildReportWorkflowData(documentType, stepData);

        return { ...data, documentType, selectedWorkflow: documentType };
    },
    hydrate,
    mapPayload: (data) => mapTerminalReportPayload(requireTerminalReport(data)),
    saveDraft: (data, overrides) => {
        const workflow = requireTerminalReport(data);

        return persistReportDraft(
            documentType,
            workflow.details.researchId,
            mapTerminalReportPayload(workflow),
            overrides,
        );
    },
    submit: (data, overrides) => {
        const workflow = requireTerminalReport(data);

        return persistReportSubmission(
            documentType,
            workflow.details.researchId,
            mapTerminalReportPayload(workflow),
            overrides,
        );
    },
    recovery: {
        documentType,
        documentLabel: 'Terminal Report',
        fields: commonReportRecoveryFields,
        omittedKeys: [
            'cumulativeTargetValue',
            'cumulativeActualValue',
            'physicalVariance',
            'varianceExplanation',
            'issues',
            'correctiveActions',
            'nextPeriodActivities',
        ],
        legacyKey: (agencyId, email) =>
            `rikms.terminal-report.recovery.${agencyId}:${email}`,
    },
};
