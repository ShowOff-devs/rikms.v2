import ReportDocumentTypeStep from '@/components/upload/reports/ReportDocumentTypeStep';
import ReportMetadataStep from '@/components/upload/reports/ReportMetadataStep';
import ReportPAPClassificationStep from '@/components/upload/reports/ReportPAPClassificationStep';
import ReportSDGStep from '@/components/upload/reports/ReportSDGStep';
import {
    PARDetailsStep,
    PARFinancialsStep,
    PARHighlightsStep,
    PARPerformanceStep,
    PARReviewStep,
} from '@/features/reports/par/components';
import { parWorkflow } from '@/features/reports/par/workflow';
import type { UploadWizardConfig } from '@/types/uploadWizard';

const projectAccomplishmentStepSchemas = parWorkflow.stepSchemas;
const initialData = parWorkflow.createInitialData();

export const projectAccomplishmentUploadConfig: UploadWizardConfig = {
    type: 'project-accomplishment',
    title: 'Project Accomplishment Report Upload',
    description:
        'Prepare a project accomplishment report with the full 9-step workflow.',
    eyebrow: 'Project Accomplishment Report',
    defaultStartStepId: 'details',
    initialCompletedStepIds: ['doc-type'],
    lockedStepIds: ['doc-type'],
    startStepBackHref: '/agency/upload',
    draftRoute: {
        documentType: 'project-accomplishment',
        basePath: '/agency/upload/project-accomplishment',
    },
    reportWorkflow: parWorkflow,
    steps: [
        {
            id: 'doc-type',
            title: 'Doc Type',
            description:
                'Confirm this submission as a project accomplishment report.',
            defaultValues: {
                documentType: initialData.documentType,
                selectedWorkflow: initialData.selectedWorkflow,
            },
            schema: projectAccomplishmentStepSchemas.docType,
            component: ReportDocumentTypeStep,
        },
        {
            id: 'details',
            title: 'Details',
            description: 'Capture project and accomplishment report details.',
            defaultValues: initialData.details,
            schema: projectAccomplishmentStepSchemas.details,
            component: PARDetailsStep,
        },
        {
            id: 'ai-metadata',
            title: 'AI Metadata',
            description:
                'Review extracted metadata from the backend AI pipeline.',
            defaultValues: initialData.aiMetadata,
            schema: projectAccomplishmentStepSchemas.aiMetadata,
            component: ReportMetadataStep,
        },
        {
            id: 'performance',
            title: 'Performance',
            description: 'Document project performance indicators.',
            defaultValues: initialData.performance,
            schema: projectAccomplishmentStepSchemas.performance,
            component: PARPerformanceStep,
        },
        {
            id: 'pap-classification',
            title: 'PAP Classification',
            description: 'Classify the report under the appropriate PAP.',
            defaultValues: initialData.papClassification,
            schema: projectAccomplishmentStepSchemas.papClassification,
            component: ReportPAPClassificationStep,
        },
        {
            id: 'financials',
            title: 'Financials',
            description: 'Capture budget and expenditure information.',
            defaultValues: initialData.financials,
            schema: projectAccomplishmentStepSchemas.financials,
            component: PARFinancialsStep,
        },
        {
            id: 'highlights',
            title: 'Highlights',
            description: 'Summarize accomplishments, issues, and outcomes.',
            defaultValues: initialData.highlights,
            schema: projectAccomplishmentStepSchemas.highlights,
            component: PARHighlightsStep,
        },
        {
            id: 'sdg-tagging',
            title: 'SDG Tagging',
            description: 'Tag the report against relevant SDG goals.',
            defaultValues: initialData.sdgTagging,
            schema: projectAccomplishmentStepSchemas.sdgTagging,
            component: ReportSDGStep,
            nextLabel: 'Review & Submit',
        },
        {
            id: 'review',
            title: 'Review',
            description:
                'Review the prepared project accomplishment report submission.',
            defaultValues: initialData.review,
            schema: projectAccomplishmentStepSchemas.review,
            component: PARReviewStep,
            hideNavigation: true,
        },
    ],
};
