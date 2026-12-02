import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it, vi } from 'vitest';
import ReportMetadataStep from '@/components/upload/reports/ReportMetadataStep';
import { projectAccomplishmentUploadConfig as config } from '@/config/upload/projectAccomplishmentUploadConfig';
import { parWorkflow } from '@/features/reports/par/workflow';
import type { UploadWizardStepProps } from '@/types/uploadWizard';

vi.mock('@/components/upload/reports/ReportStepLayout', () => ({
    default: ({ children }: { children: ReactNode }) => <>{children}</>,
}));

it('explains PAR metadata recovery and shows the server save time and Save Draft', () => {
    const step = config.steps.find(
        (candidate) => candidate.id === 'ai-metadata',
    );

    if (!step) {
        throw new Error('The PAR metadata step is unavailable.');
    }

    const initial = parWorkflow.createInitialData();
    const props: UploadWizardStepProps = {
        config,
        step,
        stepIndex: 2,
        totalSteps: config.steps.length,
        state: {
            activeStepId: 'ai-metadata',
            completedStepIds: [],
            stepData: {
                details: {
                    ...initial.details,
                    serverUpdatedAt: '2026-11-25T03:04:05Z',
                },
            },
            draftSavedAt: null,
            draftStatus: 'unsaved',
            draftError: null,
            validationErrors: {},
        },
        stepData: initial.aiMetadata,
        setStepData: vi.fn(),
        setWorkflowStepData: vi.fn(),
        goBack: vi.fn(),
        goNext: vi.fn(),
        goToStep: vi.fn(),
        saveDraft: vi.fn(),
        applyBackendErrors: vi.fn(),
        markSubmissionComplete: vi.fn(),
        errors: {},
    };

    const markup = renderToStaticMarkup(<ReportMetadataStep {...props} />);
    expect(markup).toContain(
        'Browser recovery cannot restore unsaved metadata text.',
    );
    expect(markup).toContain('Unsaved changes. Last confirmed saved');
    expect(markup).toContain('Save Draft');
    expect(markup).toContain('Run AI Analysis');
});
