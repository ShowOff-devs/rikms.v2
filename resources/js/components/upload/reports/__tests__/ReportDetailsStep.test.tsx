import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import type { FieldErrors } from 'react-hook-form';
import { describe, expect, it, vi } from 'vitest';
import ReportDetailsStep from '@/components/upload/reports/ReportDetailsStep';
import { projectAccomplishmentUploadConfig } from '@/config/upload/projectAccomplishmentUploadConfig';
import { PARDetailsStep } from '@/features/reports/par/components';
import { createReportDetailsData } from '@/lib/upload/report-workflow';
import type { ReportDetailsData } from '@/types/upload/reportWorkflow';
import type { UploadWizardStepProps } from '@/types/uploadWizard';

vi.mock('@/components/upload/reports/ReportStepLayout', () => ({
    default: ({ children }: { children: ReactNode }) => <>{children}</>,
}));

vi.mock('@/lib/upload/upload-limits', () => ({
    uploadLimitBytes: (megabytes: number) => megabytes * 1024 * 1024,
    uploadLimitLabel: (megabytes: number) => `${megabytes} MB`,
    useEffectiveUploadLimitMb: () => 10,
}));

function renderDetails(
    details: ReportDetailsData,
    errors: FieldErrors = {},
    parUpload = false,
) {
    const step = projectAccomplishmentUploadConfig.steps.find(
        (item) => item.id === 'details',
    );

    if (!step) {
        throw new Error('Details step is unavailable.');
    }

    const props: UploadWizardStepProps = {
        config: projectAccomplishmentUploadConfig,
        step,
        stepIndex: 1,
        totalSteps: 9,
        state: {
            activeStepId: 'details',
            completedStepIds: ['doc-type'],
            stepData: { details },
            draftSavedAt: null,
            draftStatus: 'unsaved',
            draftError: null,
            validationErrors: {},
        },
        stepData: details,
        setStepData: vi.fn(),
        setWorkflowStepData: vi.fn(),
        goBack: vi.fn(),
        goNext: vi.fn(),
        goToStep: vi.fn(),
        saveDraft: vi.fn(),
        uploadPARPdf: parUpload ? vi.fn() : undefined,
        replacePARPdf: parUpload ? vi.fn() : undefined,
        applyBackendErrors: vi.fn(),
        markSubmissionComplete: vi.fn(),
        errors,
    };

    return renderToStaticMarkup(<ReportDetailsStep {...props} />);
}

function renderPARDetails(details: ReportDetailsData) {
    const step = projectAccomplishmentUploadConfig.steps.find(
        (item) => item.id === 'details',
    );

    if (!step) {
        throw new Error('Details step is unavailable.');
    }

    const props = {
        config: projectAccomplishmentUploadConfig,
        step,
        stepIndex: 1,
        totalSteps: 9,
        state: {
            activeStepId: 'details',
            completedStepIds: ['doc-type'],
            stepData: { details },
            draftSavedAt: null,
            draftStatus: 'unsaved',
            draftError: null,
            validationErrors: {},
        },
        stepData: details,
        setStepData: vi.fn(),
        setWorkflowStepData: vi.fn(),
        goBack: vi.fn(),
        goNext: vi.fn(),
        goToStep: vi.fn(),
        saveDraft: vi.fn(),
        applyBackendErrors: vi.fn(),
        markSubmissionComplete: vi.fn(),
        errors: {},
    } satisfies UploadWizardStepProps;

    return renderToStaticMarkup(<PARDetailsStep {...props} />);
}

describe('ReportDetailsStep validation UX', () => {
    it('shows the attached PAR filename and only permits replacement with server capability', () => {
        const details: ReportDetailsData = {
            ...createReportDetailsData(),
            researchId: '9',
            uploadedFileId: '12',
            uploadedFileName: 'current-project.pdf',
            uploadedFileSize: 1024,
            uploadStatus: 'uploaded',
        };
        const editable = renderDetails(
            { ...details, parMainPdfCanReplace: true },
            {},
            true,
        );
        expect(editable).toContain('current-project.pdf');
        expect(editable).toContain('1.0 KB');
        expect(editable).toContain('Replace PDF');
        expect(editable).not.toContain('Browse File');
        const protectedReport = renderDetails(
            { ...details, parMainPdfCanReplace: false },
            {},
            true,
        );
        expect(protectedReport).toContain(
            '/api/agency/research/9/files/12/download',
        );
        expect(protectedReport).not.toContain('Replace PDF');
    });

    it('renders a confirmed PAR PDF without showing stale filename validation', () => {
        const markup = renderDetails(
            {
                ...createReportDetailsData(),
                uploadedFileId: '3',
                uploadedFileName: 'confirmed.pdf',
                uploadStatus: 'uploaded',
            },
            {
                uploadedFile: {
                    type: 'custom',
                    message: 'Select a PDF before continuing.',
                },
            },
            true,
        );
        expect(markup).toContain('confirmed.pdf');
        expect(markup).not.toContain('Select a PDF before continuing.');
        expect(markup).not.toContain('Upload a PDF file up to');
    });

    it('shows friendly inline errors and never labels an invalid agency as auto-filled', () => {
        const details = createReportDetailsData();
        const markup = renderDetails(details, {
            agency: {
                type: 'custom',
                message:
                    'Agency context is unavailable. Contact an administrator before continuing.',
            },
            projectStartDate: {
                type: 'custom',
                message: 'Project start date is required.',
            },
            reportingYear: {
                type: 'custom',
                message: 'Enter a four-digit reporting year.',
            },
        });

        expect(markup).toContain('Agency unavailable');
        expect(markup).not.toContain('Auto-filled');
        expect(markup).toContain('aria-invalid="true"');
        expect(markup).toContain('project-start-date-error');
        expect(markup).toContain('reporting-year-error');
        expect(markup).toContain('Contact an administrator');
    });

    it('shows Auto-filled only for a valid read-only agency', () => {
        const details = {
            ...createReportDetailsData(),
            agency: 'DOST XI',
        };
        const markup = renderDetails(details);

        expect(markup).toContain('aria-readonly="true"');
        expect(markup).toContain('DOST XI');
        expect(markup).toContain('Auto-filled');
    });

    it('explains PDF re-selection after browser recovery', () => {
        const details = {
            ...createReportDetailsData(),
            browserRecoveryRestored: true,
        };
        const markup = renderDetails(details);

        expect(markup).toContain('PDF files are never stored');
        expect(markup).toContain('Select the report PDF again');
    });

    it('renders PAR reporting-period coverage fields', () => {
        const markup = renderPARDetails({
            ...createReportDetailsData(),
            periodStartDate: '',
            periodEndDate: '',
        });

        expect(markup).toContain('Reporting-period coverage');
        expect(markup).toContain('Period start date');
        expect(markup).toContain('Period end date');
    });
});
