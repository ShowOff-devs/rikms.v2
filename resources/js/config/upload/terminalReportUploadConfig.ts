import ReportDetailsStep from '@/components/upload/reports/ReportDetailsStep';
import ReportDocumentTypeStep from '@/components/upload/reports/ReportDocumentTypeStep';
import ReportFinancialsStep from '@/components/upload/reports/ReportFinancialsStep';
import ReportHighlightsStep from '@/components/upload/reports/ReportHighlightsStep';
import ReportMetadataStep from '@/components/upload/reports/ReportMetadataStep';
import ReportPAPClassificationStep from '@/components/upload/reports/ReportPAPClassificationStep';
import ReportPerformanceStep from '@/components/upload/reports/ReportPerformanceStep';
import ReportReviewStep from '@/components/upload/reports/ReportReviewStep';
import ReportSDGStep from '@/components/upload/reports/ReportSDGStep';
import { terminalReportWorkflow } from '@/features/reports/terminal/workflow';
import type { UploadWizardConfig } from '@/types/uploadWizard';

const terminalReportStepSchemas = terminalReportWorkflow.stepSchemas;
const initialData = terminalReportWorkflow.createInitialData();

export const terminalReportUploadConfig: UploadWizardConfig = {
    type: 'terminal-report',
    title: 'Terminal Report Upload',
    description:
        'Prepare a terminal report submission with the full 9-step workflow.',
    eyebrow: 'Terminal Report',
    defaultStartStepId: 'details',
    initialCompletedStepIds: ['doc-type'],
    lockedStepIds: ['doc-type'],
    startStepBackHref: '/agency/upload',
    draftRoute: {
        documentType: 'terminal-report',
        basePath: '/agency/upload/terminal-report',
    },
    reportWorkflow: terminalReportWorkflow,
    steps: [
        {
            id: 'doc-type',
            title: 'Doc Type',
            description: 'Confirm this submission as a terminal report.',
            defaultValues: {
                documentType: initialData.documentType,
                selectedWorkflow: initialData.selectedWorkflow,
            },
            schema: terminalReportStepSchemas.docType,
            component: ReportDocumentTypeStep,
        },
        {
            id: 'details',
            title: 'Details',
            description: 'Capture project and report details.',
            defaultValues: initialData.details,
            schema: terminalReportStepSchemas.details,
            component: ReportDetailsStep,
        },
        {
            id: 'ai-metadata',
            title: 'AI Metadata',
            description:
                'Review extracted metadata from the backend AI pipeline.',
            defaultValues: initialData.aiMetadata,
            schema: terminalReportStepSchemas.aiMetadata,
            component: ReportMetadataStep,
        },
        {
            id: 'performance',
            title: 'Performance',
            description: 'Document project performance indicators.',
            defaultValues: initialData.performance,
            schema: terminalReportStepSchemas.performance,
            component: ReportPerformanceStep,
        },
        {
            id: 'pap-classification',
            title: 'PAP Classification',
            description: 'Classify the report under the appropriate PAP.',
            defaultValues: initialData.papClassification,
            schema: terminalReportStepSchemas.papClassification,
            component: ReportPAPClassificationStep,
        },
        {
            id: 'financials',
            title: 'Financials',
            description: 'Capture budget and expenditure information.',
            defaultValues: initialData.financials,
            schema: terminalReportStepSchemas.financials,
            component: ReportFinancialsStep,
        },
        {
            id: 'highlights',
            title: 'Highlights',
            description: 'Summarize accomplishments, issues, and outcomes.',
            defaultValues: initialData.highlights,
            schema: terminalReportStepSchemas.highlights,
            component: ReportHighlightsStep,
        },
        {
            id: 'sdg-tagging',
            title: 'SDG Tagging',
            description: 'Tag the report against relevant SDG goals.',
            defaultValues: initialData.sdgTagging,
            schema: terminalReportStepSchemas.sdgTagging,
            component: ReportSDGStep,
            nextLabel: 'Review & Submit',
        },
        {
            id: 'review',
            title: 'Review',
            description: 'Review the prepared terminal report submission.',
            defaultValues: initialData.review,
            schema: terminalReportStepSchemas.review,
            component: ReportReviewStep,
            hideNavigation: true,
        },
    ],
};
