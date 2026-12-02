import type { ComponentType } from 'react';
import type { FieldErrors } from 'react-hook-form';
import type { z } from 'zod';
import type { PARValidationIssue } from '@/features/reports/par/validation-feedback';
import type { ReportWorkflowDefinition } from '@/features/reports/workflow-definition';
import type { AgencyResearchRecord } from '@/lib/agency/agency-research-service';
import type { ReportPersistenceOverrides } from '@/lib/upload/services/report-upload-service';

export type UploadFlowType =
    | 'research'
    | 'terminal-report'
    | 'project-accomplishment';

export type UploadStepId =
    | 'doc-type'
    | 'upload'
    | 'details'
    | 'ai-metadata'
    | 'performance'
    | 'pap-classification'
    | 'financials'
    | 'highlights'
    | 'sdg-tagging'
    | 'access'
    | 'review';

export type UploadWizardStepData = object;

export type UploadWizardState = {
    activeStepId: UploadStepId;
    completedStepIds: UploadStepId[];
    stepData: Partial<Record<UploadStepId, UploadWizardStepData>>;
    draftSavedAt: string | null;
    draftStatus: UploadDraftStatus;
    draftError: string | null;
    validationErrors: Partial<Record<UploadStepId, FieldErrors>>;
};

export type UploadDraftStatus =
    | 'idle'
    | 'loading'
    | 'unsaved'
    | 'saving'
    | 'saved'
    | 'error';

export type UploadDraftRouteConfig =
    | {
          documentType: 'terminal-report';
          basePath: '/agency/upload/terminal-report';
      }
    | {
          documentType: 'project-accomplishment';
          basePath: '/agency/upload/project-accomplishment';
      };

export type UploadWizardStepProps = {
    config: UploadWizardConfig;
    step: UploadWizardStep;
    stepIndex: number;
    totalSteps: number;
    state: UploadWizardState;
    stepData: UploadWizardStepData;
    setStepData: (data: UploadWizardStepData) => void;
    setWorkflowStepData: (
        stepId: UploadStepId,
        data: UploadWizardStepData,
    ) => void;
    goBack: () => void;
    goNext: () => void;
    goToStep: (stepId: UploadStepId) => void;
    saveDraft: (overrides?: ReportPersistenceOverrides) => Promise<boolean>;
    uploadPARPdf?: (file: File) => Promise<void>;
    replacePARPdf?: (file: File) => Promise<void>;
    writePARSupportingFile?: (
        change: { file: File } | { removeId: string },
    ) => Promise<void>;
    patchPARAiEvidence?: (fileId: string, values: object) => void;
    submitPAR?: () => Promise<AgencyResearchRecord>;
    applyBackendErrors: (
        errors: Record<string, string[] | string>,
        stayOnStep?: boolean,
    ) => void;
    markSubmissionComplete: () => void;
    errors: FieldErrors;
    parIssues?: readonly PARValidationIssue[];
};

export type UploadWizardStep = {
    id: UploadStepId;
    title: string;
    description: string;
    defaultValues?: UploadWizardStepData;
    schema?: z.ZodTypeAny;
    component?: ComponentType<UploadWizardStepProps>;
    hideNavigation?: boolean;
    nextLabel?: string;
};

export type UploadWizardConfig = {
    type: UploadFlowType;
    title: string;
    description: string;
    eyebrow: string;
    steps: UploadWizardStep[];
    defaultStartStepId?: UploadStepId;
    initialCompletedStepIds?: UploadStepId[];
    lockedStepIds?: UploadStepId[];
    startStepBackHref?: string;
    draftRoute?: UploadDraftRouteConfig;
    reportWorkflow?: ReportWorkflowDefinition;
};
