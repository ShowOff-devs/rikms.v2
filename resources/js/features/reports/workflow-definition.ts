import type { ZodTypeAny } from 'zod';
import type {
    AgencyResearchPayload,
    AgencyResearchRecord,
} from '@/lib/agency/agency-research-service';
import type { ReportRecoveryFieldPolicy } from '@/lib/upload/draft-recovery';
import type { ReportPersistenceOverrides } from '@/lib/upload/services/report-upload-service';
import type {
    ReportDocumentType,
    ReportWorkflowData,
} from '@/types/upload/reportWorkflow';
import type { UploadWizardState } from '@/types/uploadWizard';

export type ReportRecoveryPolicy = {
    documentType: ReportDocumentType;
    documentLabel: string;
    legacyKey?: (agencyId: string, email: string) => string;
    fields: ReportRecoveryFieldPolicy;
    omittedKeys?: readonly string[];
};

export const commonReportRecoveryFields = {
    details: [
        'reportTitle',
        'reportDescription',
        'projectStartDate',
        'projectEndDate',
        'reportingPeriod',
        'reportingYear',
        'lastWizardStep',
    ],
    'ai-metadata': [
        'selectedPublicMetadata',
        'aiGeneratedFields',
        'userEditedFields',
        'metadataValidated',
    ],
    performance: [
        'performanceProjects',
        'physicalAccomplishmentPercent',
        'performanceRemarks',
    ],
    'pap-classification': [
        'papCategories',
        'papDescription',
        'beneficiarySectors',
        'aiSuggestionApplied',
    ],
    financials: [
        'allocatedBudget',
        'releasedAmount',
        'obligatedAmount',
        'usedBudget',
        'financialAsOfDate',
        'remainingBalance',
        'utilizationRate',
        'financialValidated',
    ],
    highlights: ['highlightTitle', 'highlightDescription', 'featuredHighlight'],
    'sdg-tagging': [
        'selectedSDGs',
        'aiSuggestedSDGs',
        'aiSuggestionsApplied',
        'sdgSelectionValidated',
    ],
} satisfies ReportRecoveryFieldPolicy;

export type ReportWorkflowDefinition = {
    documentType: ReportDocumentType;
    reportingPeriods: readonly string[];
    stepSchemas: Record<string, ZodTypeAny>;
    createInitialData: () => ReportWorkflowData;
    buildData: (stepData: UploadWizardState['stepData']) => ReportWorkflowData;
    hydrate: (
        record: AgencyResearchRecord,
        agencyName?: string,
    ) => ReportWorkflowData;
    mapPayload: (data: ReportWorkflowData) => AgencyResearchPayload;
    saveDraft: (
        data: ReportWorkflowData,
        overrides?: ReportPersistenceOverrides,
    ) => Promise<AgencyResearchRecord>;
    submit: (
        data: ReportWorkflowData,
        overrides?: ReportPersistenceOverrides,
    ) => Promise<AgencyResearchRecord>;
    recovery: ReportRecoveryPolicy;
};

export function requireReportWorkflow(
    definition: ReportWorkflowDefinition | undefined,
): ReportWorkflowDefinition {
    if (!definition) {
        throw new Error('The report workflow definition is unavailable.');
    }

    return definition;
}
