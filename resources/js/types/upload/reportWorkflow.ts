import type {
    PublicMetadataField,
    PublicMetadataKey,
} from '@/lib/agency/agency-research-service';

export type ReportDocumentType = 'terminal-report' | 'project-accomplishment';

export type PARReportingPeriod = 'Q1' | 'Q2' | 'Q3' | 'Q4' | 'Annual';

export type TerminalReportReportingPeriod = 'Final';

export type ReportWorkflowSelection = ReportDocumentType | 'research-study';

export type ReportUploadStatus = 'idle' | 'uploading' | 'uploaded' | 'error';

export type ReportExtractionStatus = 'idle' | 'running' | 'success' | 'error';

export type ReportProjectStatus =
    | 'not-reported'
    | 'not-started'
    | 'in-progress'
    | 'substantially-complete'
    | 'completed';

export type BeneficiarySector =
    | 'government'
    | 'academe'
    | 'business'
    | 'civil-society'
    | 'media';

export type ReportReviewStatus = 'not-reviewed' | 'reviewed';

export type ReportDraftStatus = 'not-saved' | 'saved';

export type ReportSubmissionStatus = 'draft' | 'pending' | 'submitted';

export type ReportMetadataKey =
    | 'title'
    | 'abstract'
    | 'methodology'
    | 'reviewOfRelatedLiterature'
    | 'theoreticalFramework'
    | 'resultsAndDiscussion'
    | 'keywords'
    | 'authors';

export type ReportDocTypeData = {
    documentType: ReportDocumentType;
    selectedWorkflow: ReportWorkflowSelection;
};

export type ReportDetailsData = {
    uploadedFile: File | null;
    researchId?: string;
    uploadedFileId?: string;
    uploadedFileName?: string;
    uploadedFileType?: string;
    uploadedFileSize?: number;
    uploadError?: string | null;
    browserRecoveryRestored?: boolean;
    reportTitle: string;
    reportDescription: string;
    projectStartDate: string;
    projectEndDate: string;
    reportingPeriod: string;
    reportingYear: string;
    periodStartDate?: string;
    periodEndDate?: string;
    agency: string;
    uploadStatus: ReportUploadStatus;
    lastWizardStep?: string | null;
    serverUpdatedAt?: string | null;
    serverDraftVersion?: number | null;
    parMainPdfCanReplace?: boolean;
    parPdfWasReplaced?: boolean;
};

export type ReportAIMetadataFields = {
    title: string;
    abstract: string;
    methodology: string;
    reviewOfRelatedLiterature: string;
    theoreticalFramework: string;
    resultsAndDiscussion: string;
    keywords: string[];
    authors: string[];
};

export type ReportAIMetadataData = {
    manualMetadataFileId?: string;
    aiAnalysisStarted: boolean;
    aiAnalysisCompleted: boolean;
    extractionStatus: ReportExtractionStatus;
    extractedMetadata: ReportAIMetadataFields;
    selectedPublicMetadata: ReportMetadataKey[];
    aiGeneratedFields: ReportMetadataKey[];
    userEditedFields: ReportMetadataKey[];
    metadataValidated: boolean;
    analysisMessage?: string | null;
    analysisSourceFileId?: string;
    analysisSourceChecksum?: string;
    suggestions?: ReportAIMetadataFields;
    suggestedFields?: ReportMetadataKey[];
    aiAcceptedFields?: ReportMetadataKey[];
    additionalPublicMetadata?: {
        fields: PublicMetadataKey[];
        entries: PublicMetadataField[];
    };
};

export type ReportPerformanceProject = {
    id: string;
    projectName: string;
    targetValue: string | null;
    actualValue: string | null;
    targetNumericValue: number | null;
    actualNumericValue: number | null;
    cumulativeTargetValue?: number | null;
    cumulativeActualValue?: number | null;
    physicalVariance?: number | null;
    varianceExplanation?: string;
    unit: string;
    accomplishmentPercentage: number | null;
    projectStatus: ReportProjectStatus;
    remarks?: string;
};

export type ReportPerformanceData = {
    performanceProjects: ReportPerformanceProject[];
    physicalAccomplishmentPercent: number | null;
    performanceRemarks?: string;
};

export type ReportPAPClassificationData = {
    papCategories: string[];
    aiSuggestedPAPCategories: string[];
    papDescription: string;
    beneficiarySectors: BeneficiarySector[];
    aiSuggestionApplied: boolean;
};

export type ReportFinancialsData = {
    allocatedBudget: number | null;
    releasedAmount: number | null;
    obligatedAmount: number | null;
    usedBudget: number | null;
    financialAsOfDate: string;
    remainingBalance: number | null;
    utilizationRate: number | null;
    financialValidated: boolean;
    periodAllocatedBudget?: number | null;
    periodReleasedAmount?: number | null;
    periodObligatedAmount?: number | null;
    periodUsedBudget?: number | null;
    periodUtilizationRate?: number | null;
};

export type PARIssue = {
    id?: string;
    description: string;
    impact: string;
    status: 'open' | 'monitoring' | 'resolved';
};

export type PARCorrectiveAction = {
    id?: string;
    issueId?: string;
    description: string;
    owner: string;
    dueDate: string;
    status: 'planned' | 'in-progress' | 'completed' | 'deferred';
};

export type PARNextPeriodActivity = {
    id?: string;
    activity: string;
    targetValue: number | null;
    targetUnit: string;
    dueDate: string;
};

export type ReportHighlightsData = {
    highlightId?: string;
    highlightTitle: string;
    highlightDescription: string;
    supportingFiles: ReportHighlightSupportingFile[];
    featuredHighlight: boolean;
    uploadError?: string | null;
    issues?: PARIssue[];
    correctiveActions?: PARCorrectiveAction[];
    nextPeriodActivities?: PARNextPeriodActivity[];
};

export type ReportHighlightSupportingFile = {
    id: string;
    name: string;
    size: number;
    type: string;
};

export type ReportSDGTaggingData = {
    selectedSDGs: number[];
    aiSuggestedSDGs: number[];
    aiSuggestionsApplied: boolean;
    sdgSelectionValidated: boolean;
};

export type ReportReviewData = {
    reviewStatus: ReportReviewStatus;
    draftStatus: ReportDraftStatus;
    submissionStatus: ReportSubmissionStatus;
    submittedAt?: string;
};

export type ReportWorkflowData = {
    documentType: ReportDocumentType;
    selectedWorkflow: ReportWorkflowSelection;
    details: ReportDetailsData;
    aiMetadata: ReportAIMetadataData;
    performance: ReportPerformanceData;
    papClassification: ReportPAPClassificationData;
    financials: ReportFinancialsData;
    highlights: ReportHighlightsData;
    sdgTagging: ReportSDGTaggingData;
    review: ReportReviewData;
};

export type TerminalReportWorkflowData = Omit<
    ReportWorkflowData,
    'documentType' | 'selectedWorkflow' | 'details'
> & {
    documentType: 'terminal-report';
    selectedWorkflow: 'terminal-report';
    details: Omit<ReportDetailsData, 'reportingPeriod'> & {
        reportingPeriod: TerminalReportReportingPeriod | '';
    };
};

export type ProjectAccomplishmentReportWorkflowData = Omit<
    ReportWorkflowData,
    'documentType' | 'selectedWorkflow' | 'details'
> & {
    documentType: 'project-accomplishment';
    selectedWorkflow: 'project-accomplishment';
    details: Omit<ReportDetailsData, 'reportingPeriod'> & {
        reportingPeriod: PARReportingPeriod | '';
    };
};
