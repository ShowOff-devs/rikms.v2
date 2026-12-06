import { router } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { FieldErrors } from 'react-hook-form';
import type { z } from 'zod';
import { useStore } from 'zustand';
import { useShallow } from 'zustand/react/shallow';
import PlaceholderStep from '@/components/upload/steps/PlaceholderStep';
import ReportRecoveryPrompt from '@/components/upload/wizard/ReportRecoveryPrompt';
import UploadNavigation from '@/components/upload/wizard/UploadNavigation';
import UploadWizardLayout from '@/components/upload/wizard/UploadWizardLayout';
import {
    confirmPARReplacement,
    markPARMetadataStale,
} from '@/features/reports/par/replacement';
import {
    attemptPARPdf,
    attemptPARSubmission,
    createPARWriteLock,
    newPARCreationKey,
    parDraftConflict,
    parRetryStorageKey,
    parWriteMessage,
    requirePARRecord,
    sameDraftCheckpoint,
    uncertainWrite,
} from '@/features/reports/par/retry';
import { applyPARSupportingFileWrite } from '@/features/reports/par/supporting-files';
import {
    findPARValidationTarget,
    normalizePARClientErrors,
    normalizePARServerErrors,
    reconcilePARServerErrors,
} from '@/features/reports/par/validation-feedback';
import type { PARValidationIssue } from '@/features/reports/par/validation-feedback';
import { PARValidationSummary } from '@/features/reports/par/ValidationFeedback';
import { requireReportWorkflow } from '@/features/reports/workflow-definition';
import { getAgencyAiResults } from '@/lib/agency/agency-ai-results-service';
import {
    createPARWithRetryKey,
    getAgencyResearch,
    getPARMainPdf,
    replacePARMainPdf,
    submitAgencyResearch,
} from '@/lib/agency/agency-research-service';
import type {
    AgencyResearchRecord,
    PARMainPdfState,
} from '@/lib/agency/agency-research-service';
import { ApiError, apiMessage } from '@/lib/api-client';
import {
    mergeReportRecoveryStepData,
    migrateLegacyTerminalReportRecovery,
    parseReportRecovery,
    legacyReportRecoveryKey,
    reportRecoveryKey,
    serializeReportRecovery,
    shouldPersistReportRecovery,
} from '@/lib/upload/draft-recovery';
import type {
    ReportRecoveryConflictChoice,
    ReportRecoveryFieldPolicy,
    ReportRecoveryMergeResult,
    ReportRecoveryScope,
    ReportRecoverySnapshot,
} from '@/lib/upload/draft-recovery';
import { buildUploadDraftPath } from '@/lib/upload/draft-route';
import { REPORT_STEP_IDS } from '@/lib/upload/report-workflow';
import {
    removeReportFile,
    uploadReportFile,
    uploadReportHighlightFile,
    verifiedPARAnalysisFromResults,
} from '@/lib/upload/services/report-upload-service';
import { createUploadWizardStore } from '@/stores/uploadWizardStore';
import type { UploadWizardStoreApi } from '@/stores/uploadWizardStore';
import type {
    ReportAIMetadataData,
    ReportDetailsData,
    ReportHighlightsData,
    ReportWorkflowData,
} from '@/types/upload/reportWorkflow';
import type {
    UploadStepId,
    UploadWizardConfig,
    UploadWizardState,
    UploadWizardStepProps,
    UploadWizardStepData,
} from '@/types/uploadWizard';

type UploadWizardProps = {
    config: UploadWizardConfig;
    initialResearchId?: string;
    agencyName?: string;
    recoveryScope?: Omit<ReportRecoveryScope, 'draftId'>;
    legacyRecoveryKey?: string;
};

type PendingReportRecovery = {
    key: string;
    snapshot: ReportRecoverySnapshot;
    comparison: ReportRecoveryMergeResult;
};

function workflowStepData(
    data: ReportWorkflowData,
): UploadWizardState['stepData'] {
    return {
        [REPORT_STEP_IDS.docType]: {
            documentType: data.documentType,
            selectedWorkflow: data.selectedWorkflow,
        },
        [REPORT_STEP_IDS.details]: data.details,
        [REPORT_STEP_IDS.aiMetadata]: data.aiMetadata,
        [REPORT_STEP_IDS.performance]: data.performance,
        [REPORT_STEP_IDS.papClassification]: data.papClassification,
        [REPORT_STEP_IDS.financials]: data.financials,
        [REPORT_STEP_IDS.highlights]: data.highlights,
        [REPORT_STEP_IDS.sdgTagging]: data.sdgTagging,
        [REPORT_STEP_IDS.review]: data.review,
    };
}

function stalePARAiStepData(
    stepData: UploadWizardState['stepData'],
): UploadWizardState['stepData'] {
    const ai = REPORT_STEP_IDS.aiMetadata;
    const pap = REPORT_STEP_IDS.papClassification;
    const sdg = REPORT_STEP_IDS.sdgTagging;

    return {
        ...stepData,
        [ai]: markPARMetadataStale(stepData[ai] as ReportAIMetadataData),
        [pap]: { ...stepData[pap], aiSuggestionApplied: false },
        [sdg]: {
            ...stepData[sdg],
            aiSuggestedSDGs: [],
            aiSuggestionsApplied: false,
        },
    };
}

function buildFieldErrors(error: z.ZodError) {
    return error.issues.reduce<FieldErrors>((errors, issue) => {
        const field = issue.path[0]?.toString() ?? 'root';

        return {
            ...errors,
            [field]: {
                type: 'custom',
                message: issue.message,
            },
        };
    }, {});
}

function persistReportRecovery(
    scope: ReportRecoveryScope,
    wizardState: Pick<UploadWizardState, 'stepData' | 'activeStepId'>,
    baseStepData: UploadWizardState['stepData'],
    fieldPolicy: ReportRecoveryFieldPolicy,
    omittedKeys: readonly string[] = [],
) {
    const details = wizardState.stepData[
        REPORT_STEP_IDS.details
    ] as ReportDetailsData;

    try {
        window.localStorage.setItem(
            reportRecoveryKey(scope),
            serializeReportRecovery(
                scope,
                wizardState,
                {
                    draftVersion: details?.serverDraftVersion ?? null,
                    updatedAt: details?.serverUpdatedAt ?? null,
                },
                {
                    baseStepData,
                    fieldPolicy,
                    omittedKeys,
                },
            ),
        );

        return true;
    } catch {
        return false;
    }
}

function readBrowserRecovery(key: string): string | null {
    try {
        return window.localStorage.getItem(key);
    } catch {
        return null;
    }
}

function removeBrowserRecovery(key: string): void {
    try {
        window.localStorage.removeItem(key);
    } catch {
        // Browser recovery is best-effort when storage is unavailable.
    }
}

function writeBrowserRecovery(key: string, value: string): boolean {
    try {
        window.localStorage.setItem(key, value);

        return true;
    } catch {
        return false;
    }
}

export default function UploadWizard({
    config,
    initialResearchId,
    agencyName = '',
    recoveryScope,
    legacyRecoveryKey,
}: UploadWizardProps) {
    const reportWorkflow = requireReportWorkflow(config.reportWorkflow);
    const [store] = useState<UploadWizardStoreApi>(() =>
        createUploadWizardStore(config),
    );
    const [parValidation, setPARValidation] = useState<PARValidationIssue[]>(
        [],
    );
    const [validationFocus, setValidationFocus] = useState<{
        step: UploadStepId;
        path?: string;
    } | null>(null);
    const wizardFields = useRef<HTMLDivElement>(null);
    const editRevision = useRef(0);
    const saveRequest = useRef(0);
    const [parWriteLock] = useState(createPARWriteLock);
    const parCreationKey = useRef<string | null>(null);
    const parConflict = useRef(false);
    const parSaveUnconfirmed = useRef(false);
    const pendingPARUpload = useRef<AgencyResearchRecord | null>(null);
    const pendingPARUploadOperation = useRef<string | null>(null);
    const pendingPARReplacement = useRef<{
        operation: string;
        version: number;
        fileId: number;
    } | null>(null);
    const pendingPARSubmission = useRef<AgencyResearchRecord | null>(null);
    const mounted = useRef(false);
    const pageAtMount = useRef('');
    const recoveryBaseStepData = useRef(store.getState().stepData);
    const checkedRecoveryKeys = useRef(new Set<string>());
    const [pendingRecovery, setPendingRecovery] =
        useState<PendingReportRecovery | null>(null);
    const state = useStore(
        store,
        useShallow((wizardState) => ({
            activeStepId: wizardState.activeStepId,
            completedStepIds: wizardState.completedStepIds,
            stepData: wizardState.stepData,
            draftSavedAt: wizardState.draftSavedAt,
            draftStatus: wizardState.draftStatus,
            draftError: wizardState.draftError,
            validationErrors: wizardState.validationErrors,
        })),
    );
    const setActiveStep = useStore(
        store,
        (wizardState) => wizardState.setActiveStep,
    );
    const setStepDataInStore = useStore(
        store,
        (wizardState) => wizardState.setStepData,
    );
    const markStepComplete = useStore(
        store,
        (wizardState) => wizardState.markStepComplete,
    );
    const setDraftStatus = useStore(
        store,
        (wizardState) => wizardState.setDraftStatus,
    );
    const setDraftSavedAt = useStore(
        store,
        (wizardState) => wizardState.setDraftSavedAt,
    );
    const setDraftError = useStore(
        store,
        (wizardState) => wizardState.setDraftError,
    );
    const setValidationErrors = useStore(
        store,
        (wizardState) => wizardState.setValidationErrors,
    );
    const clearValidationErrors = useStore(
        store,
        (wizardState) => wizardState.clearValidationErrors,
    );
    const recoveryDetails = state.stepData[
        REPORT_STEP_IDS.details
    ] as ReportDetailsData;
    const recoveryDraftId =
        recoveryDetails?.researchId ?? initialResearchId ?? null;
    const recoveryAgencyId = recoveryScope?.agencyId ?? null;
    const recoveryUserId = recoveryScope?.userId ?? null;
    const recoveryDocumentType = reportWorkflow.recovery.documentType;
    const effectiveRecoveryScope = useMemo<ReportRecoveryScope | null>(
        () =>
            recoveryAgencyId && recoveryUserId && recoveryDocumentType
                ? {
                      agencyId: recoveryAgencyId,
                      userId: recoveryUserId,
                      documentType: recoveryDocumentType,
                      draftId: recoveryDraftId,
                  }
                : null,
        [
            recoveryAgencyId,
            recoveryDraftId,
            recoveryDocumentType,
            recoveryUserId,
        ],
    );
    const effectiveRecoveryKey = effectiveRecoveryScope
        ? reportRecoveryKey(effectiveRecoveryScope)
        : null;
    const documentLabel = reportWorkflow.recovery.documentLabel;
    const isPAR = config.type === 'project-accomplishment';

    useEffect(() => {
        mounted.current = true;
        pageAtMount.current = window.location.pathname;

        return () => {
            mounted.current = false;
        };
    }, []);

    const activeStepIndex = Math.max(
        config.steps.findIndex((step) => step.id === state.activeStepId),
        0,
    );
    const activeStep = config.steps[activeStepIndex];
    const StepComponent = activeStep.component ?? PlaceholderStep;
    const patchPARAiEvidence = useCallback(
        (fileId: string, values: object) => {
            const data = store.getState().stepData;

            if (
                (data[REPORT_STEP_IDS.details] as ReportDetailsData)
                    .uploadedFileId === fileId
            ) {
                setStepDataInStore(REPORT_STEP_IDS.aiMetadata, {
                    ...data[REPORT_STEP_IDS.aiMetadata],
                    ...values,
                });
            }
        },
        [setStepDataInStore, store],
    );
    const activeStepData = state.stepData[activeStep.id] ?? {};
    const currentPARIssues = parValidation.filter(
        (issue) => issue.step === activeStep.id,
    );
    const groupedPARFields = new Map<string, string[]>();

    for (const issue of currentPARIssues) {
        const field = issue.path || 'root';
        groupedPARFields.set(field, [
            ...new Set([
                ...(groupedPARFields.get(field) ?? []),
                ...issue.messages,
            ]),
        ]);
    }

    const parFields: FieldErrors = Object.fromEntries(
        [...groupedPARFields].map(([path, messages]) => [
            path,
            { type: 'custom', message: messages.join(' ') },
        ]),
    );

    useEffect(() => {
        if (!validationFocus || validationFocus.step !== activeStep.id) {
            return;
        }

        const frame = window.requestAnimationFrame(() => {
            const target = findPARValidationTarget(
                wizardFields.current,
                validationFocus.path,
            );
            target?.focus();
            target?.scrollIntoView?.({ block: 'nearest' });
        });

        return () => window.cancelAnimationFrame(frame);
    }, [activeStep.id, validationFocus]);

    const updatePARValidation = (
        step: UploadStepId,
        before: UploadWizardState['stepData'],
        data: UploadWizardStepData,
    ) => {
        const after = { ...before, [step]: data };
        const schema = config.steps.find((item) => item.id === step)?.schema;
        setPARValidation((previous) => {
            const hasClientErrors = previous.some(
                (issue) => issue.source === 'client' && issue.step === step,
            );
            const result = hasClientErrors
                ? schema?.safeParse(data)
                : undefined;

            return [
                ...previous.filter(
                    (issue) => issue.source === 'client' && issue.step !== step,
                ),
                ...reconcilePARServerErrors(
                    previous.filter((issue) => issue.source === 'server'),
                    before,
                    after,
                ),
                ...(result && !result.success
                    ? normalizePARClientErrors(step, result.error.issues)
                    : []),
            ];
        });
    };

    const refreshVisibleValidation = (data: UploadWizardStepData) => {
        if (
            !activeStep.schema ||
            Object.keys(state.validationErrors[activeStep.id] ?? {}).length ===
                0
        ) {
            return;
        }

        const result = activeStep.schema.safeParse(data);

        if (result.success) {
            clearValidationErrors(activeStep.id);
        } else {
            setValidationErrors(activeStep.id, buildFieldErrors(result.error));
        }
    };

    const setActiveStepData = (data: UploadWizardStepData) => {
        editRevision.current += 1;

        if (isPAR && activeStep.id === REPORT_STEP_IDS.aiMetadata) {
            const details = store.getState().stepData[
                REPORT_STEP_IDS.details
            ] as ReportDetailsData;
            const { title, abstract } = (data as ReportAIMetadataData)
                .extractedMetadata;

            if (
                details.reportTitle !== title ||
                details.reportDescription !== abstract
            ) {
                setStepDataInStore(REPORT_STEP_IDS.details, {
                    ...details,
                    reportTitle: title,
                    reportDescription: abstract,
                });
            }
        }

        if (isPAR && activeStep.id === REPORT_STEP_IDS.details) {
            const stepData = store.getState().stepData;
            const current = stepData[
                REPORT_STEP_IDS.details
            ] as ReportDetailsData;
            const next = data as ReportDetailsData;
            const metadata = stepData[
                REPORT_STEP_IDS.aiMetadata
            ] as ReportAIMetadataData;
            const edited = [
                ...(next.reportTitle !== current.reportTitle
                    ? ['title' as const]
                    : []),
                ...(next.reportDescription !== current.reportDescription
                    ? ['abstract' as const]
                    : []),
            ];

            if (edited.length) {
                setStepDataInStore(REPORT_STEP_IDS.aiMetadata, {
                    ...metadata,
                    extractedMetadata: {
                        ...metadata.extractedMetadata,
                        title: next.reportTitle,
                        abstract: next.reportDescription,
                    },
                    userEditedFields: [
                        ...new Set([...metadata.userEditedFields, ...edited]),
                    ],
                } satisfies ReportAIMetadataData);
            }

            data = {
                ...data,
                researchId: current.researchId,
                serverUpdatedAt: current.serverUpdatedAt,
                serverDraftVersion: current.serverDraftVersion,
            } satisfies UploadWizardStepData;
        }

        const before = store.getState().stepData;
        setStepDataInStore(activeStep.id, data);

        if (isPAR) {
            updatePARValidation(activeStep.id, before, data);
        } else {
            refreshVisibleValidation(data);
        }

        setDraftError(null);
        setDraftStatus('unsaved');
    };

    const setWorkflowStepData = (
        stepId: UploadStepId,
        data: UploadWizardStepData,
    ) => {
        editRevision.current += 1;
        const before = store.getState().stepData;
        setStepDataInStore(stepId, data);

        if (isPAR) {
            updatePARValidation(stepId, before, data);
        }

        setDraftError(null);
        setDraftStatus('unsaved');
    };

    const validateStep = () => {
        if (!activeStep.schema) {
            clearValidationErrors(activeStep.id);

            return true;
        }

        const result = activeStep.schema.safeParse(activeStepData);

        if (isPAR) {
            const issues = result.success
                ? []
                : normalizePARClientErrors(activeStep.id, result.error.issues);
            setPARValidation((previous) => [
                ...previous.filter(
                    (issue) =>
                        issue.source !== 'client' ||
                        issue.step !== activeStep.id,
                ),
                ...issues,
            ]);

            if (issues.length) {
                setValidationFocus({
                    step: activeStep.id,
                    path: issues[0].path,
                });
            }

            return result.success;
        }

        if (result.success) {
            clearValidationErrors(activeStep.id);

            return true;
        }

        const fieldErrors = buildFieldErrors(result.error);
        const firstInvalidField = Object.keys(fieldErrors)[0];

        setValidationErrors(activeStep.id, fieldErrors);
        window.setTimeout(() => {
            const field = firstInvalidField
                ? document.querySelector<HTMLElement>(
                      `[data-validation-field="${firstInvalidField}"]`,
                  )
                : null;

            (
                field ??
                document.querySelector<HTMLElement>('[data-validation-summary]')
            )?.focus();
        });

        return false;
    };

    const selectStep = (stepId: UploadStepId) => {
        if (parWriteLock.isPending()) {
            return;
        }

        if (
            !config.lockedStepIds?.includes(stepId) &&
            (stepId === state.activeStepId ||
                state.completedStepIds.includes(stepId) ||
                Object.keys(state.validationErrors[stepId] ?? {}).length > 0 ||
                parValidation.some((issue) => issue.step === stepId))
        ) {
            setActiveStep(requireCurrentPARAnalysis(stepId));
        }
    };

    const requireCurrentPARAnalysis = (target: UploadStepId): UploadStepId => {
        const current = store.getState().stepData;
        const details = current[REPORT_STEP_IDS.details] as ReportDetailsData;
        const metadata = current[
            REPORT_STEP_IDS.aiMetadata
        ] as ReportAIMetadataData;
        const aiIndex = config.steps.findIndex(
            (step) => step.id === REPORT_STEP_IDS.aiMetadata,
        );

        return isPAR &&
            !(
                metadata.manualMetadataFileId &&
                metadata.manualMetadataFileId === details.uploadedFileId
            ) &&
            (!metadata.aiAnalysisCompleted ||
                metadata.analysisSourceFileId !== details.uploadedFileId) &&
            config.steps.findIndex((step) => step.id === target) > aiIndex
            ? REPORT_STEP_IDS.aiMetadata
            : target;
    };

    const goBack = () => {
        if (parWriteLock.isPending()) {
            return;
        }

        if (
            activeStep.id === config.defaultStartStepId &&
            config.startStepBackHref
        ) {
            router.visit(config.startStepBackHref);

            return;
        }

        const previousStep = config.steps[activeStepIndex - 1];

        if (previousStep) {
            setActiveStep(previousStep.id);
        }
    };

    useEffect(() => {
        const currentDetails = store.getState().stepData[
            REPORT_STEP_IDS.details
        ] as ReportDetailsData;

        if (!initialResearchId && agencyName && !currentDetails.agency) {
            setStepDataInStore(REPORT_STEP_IDS.details, {
                ...currentDetails,
                agency: agencyName,
            });
        }
    }, [agencyName, initialResearchId, setStepDataInStore, store]);

    useEffect(() => {
        if (
            initialResearchId ||
            !effectiveRecoveryScope ||
            !effectiveRecoveryKey ||
            checkedRecoveryKeys.current.has(effectiveRecoveryKey)
        ) {
            return;
        }

        checkedRecoveryKeys.current.add(effectiveRecoveryKey);
        let recovered = readBrowserRecovery(effectiveRecoveryKey);

        if (!recovered) {
            const isolatedLegacyKey = legacyReportRecoveryKey(
                effectiveRecoveryScope,
            );
            recovered = readBrowserRecovery(isolatedLegacyKey);

            if (
                recovered &&
                writeBrowserRecovery(effectiveRecoveryKey, recovered)
            ) {
                removeBrowserRecovery(isolatedLegacyKey);
            }
        }

        if (!recovered && legacyRecoveryKey) {
            const legacyRecovery = readBrowserRecovery(legacyRecoveryKey);

            if (legacyRecovery) {
                try {
                    recovered = migrateLegacyTerminalReportRecovery(
                        legacyRecovery,
                        effectiveRecoveryScope,
                    );

                    if (writeBrowserRecovery(effectiveRecoveryKey, recovered)) {
                        removeBrowserRecovery(legacyRecoveryKey);
                    }
                } catch {
                    removeBrowserRecovery(legacyRecoveryKey);
                }
            }
        }

        if (!recovered) {
            return;
        }

        try {
            const snapshot = parseReportRecovery(
                recovered,
                effectiveRecoveryScope,
            );
            setPendingRecovery({
                key: effectiveRecoveryKey,
                snapshot,
                comparison: mergeReportRecoveryStepData(
                    snapshot.baseStepData,
                    snapshot.stepData,
                    store.getState().stepData,
                    reportWorkflow.recovery.fields,
                    {},
                    reportWorkflow.recovery.omittedKeys,
                ),
            });
        } catch {
            removeBrowserRecovery(effectiveRecoveryKey);
            removeBrowserRecovery(
                legacyReportRecoveryKey(effectiveRecoveryScope),
            );
        }
    }, [
        effectiveRecoveryKey,
        effectiveRecoveryScope,
        initialResearchId,
        legacyRecoveryKey,
        reportWorkflow.recovery.fields,
        reportWorkflow.recovery.omittedKeys,
        store,
    ]);

    useEffect(() => {
        if (!initialResearchId) {
            return;
        }

        let cancelled = false;
        const controller = new AbortController();
        setDraftStatus('loading');

        void getAgencyResearch(initialResearchId)
            .then(async (record) => {
                if (cancelled) {
                    return;
                }

                const workflow = reportWorkflow.hydrate(record, agencyName);

                if (isPAR && workflow.details.uploadedFileId) {
                    const results = await getAgencyAiResults(
                        String(record.id),
                        controller.signal,
                    ).catch(() => null);

                    if (cancelled) {
                        return;
                    }

                    if (results) {
                        Object.assign(
                            workflow.aiMetadata,
                            verifiedPARAnalysisFromResults(
                                workflow.details,
                                results,
                            ),
                        );
                    }
                }

                const requestedStep = workflow.details.lastWizardStep;
                const savedStep = config.steps.some(
                    (step) => step.id === requestedStep,
                )
                    ? (requestedStep as UploadStepId)
                    : (config.defaultStartStepId ?? config.steps[0].id);
                const aiIndex = config.steps.findIndex(
                    (step) => step.id === REPORT_STEP_IDS.aiMetadata,
                );
                const activeStep =
                    isPAR &&
                    !workflow.aiMetadata.manualMetadataFileId &&
                    !workflow.aiMetadata.aiAnalysisCompleted &&
                    config.steps.findIndex((step) => step.id === savedStep) >
                        aiIndex
                        ? REPORT_STEP_IDS.aiMetadata
                        : savedStep;
                const activeIndex = config.steps.findIndex(
                    (step) => step.id === activeStep,
                );
                const stepData = workflowStepData(workflow);
                const completed = config.steps
                    .filter(
                        (step, index) =>
                            index < activeIndex ||
                            step.schema?.safeParse(stepData[step.id]).success,
                    )
                    .map((step) => step.id);

                recoveryBaseStepData.current = stepData;
                store.getState().hydrate(stepData, activeStep, completed);

                if (recoveryScope) {
                    const savedScope: ReportRecoveryScope = {
                        ...recoveryScope,
                        draftId: String(record.id),
                    };
                    const key = reportRecoveryKey(savedScope);

                    if (!checkedRecoveryKeys.current.has(key)) {
                        checkedRecoveryKeys.current.add(key);
                        let recovered = readBrowserRecovery(key);

                        if (!recovered) {
                            const isolatedLegacyKey =
                                legacyReportRecoveryKey(savedScope);
                            recovered = readBrowserRecovery(isolatedLegacyKey);

                            if (
                                recovered &&
                                writeBrowserRecovery(key, recovered)
                            ) {
                                removeBrowserRecovery(isolatedLegacyKey);
                            }
                        }

                        if (recovered) {
                            try {
                                const snapshot = parseReportRecovery(
                                    recovered,
                                    savedScope,
                                );
                                setPendingRecovery({
                                    key,
                                    snapshot,
                                    comparison: mergeReportRecoveryStepData(
                                        snapshot.baseStepData,
                                        snapshot.stepData,
                                        stepData,
                                        reportWorkflow.recovery.fields,
                                        {},
                                        reportWorkflow.recovery.omittedKeys,
                                    ),
                                });
                            } catch {
                                removeBrowserRecovery(key);
                                removeBrowserRecovery(
                                    legacyReportRecoveryKey(savedScope),
                                );
                            }
                        }
                    }
                }
            })
            .catch((error: unknown) => {
                if (!cancelled) {
                    setDraftError(
                        apiMessage(error, 'Unable to load the report draft.'),
                    );
                    setDraftStatus('error');
                }
            });

        return () => {
            cancelled = true;
            controller.abort();
        };
    }, [
        agencyName,
        config,
        initialResearchId,
        isPAR,
        recoveryScope,
        reportWorkflow,
        setDraftError,
        setDraftStatus,
        store,
    ]);

    useEffect(() => {
        if (
            !effectiveRecoveryScope ||
            editRevision.current === 0 ||
            !shouldPersistReportRecovery(state.draftStatus)
        ) {
            return;
        }

        persistReportRecovery(
            effectiveRecoveryScope,
            {
                stepData: state.stepData,
                activeStepId: state.activeStepId,
            },
            recoveryBaseStepData.current,
            reportWorkflow.recovery.fields,
            reportWorkflow.recovery.omittedKeys,
        );
    }, [
        effectiveRecoveryScope,
        reportWorkflow.recovery.fields,
        reportWorkflow.recovery.omittedKeys,
        state.activeStepId,
        state.draftStatus,
        state.stepData,
    ]);

    useEffect(() => {
        const beforeUnload = (event: BeforeUnloadEvent) => {
            if (!shouldPersistReportRecovery(store.getState().draftStatus)) {
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        };

        window.addEventListener('beforeunload', beforeUnload);

        return () => window.removeEventListener('beforeunload', beforeUnload);
    }, [store]);

    useEffect(() => {
        if (!isPAR) {
            return;
        }

        return router.on('before', (event) => {
            const current = store.getState();

            if (
                current.activeStepId === REPORT_STEP_IDS.aiMetadata &&
                shouldPersistReportRecovery(current.draftStatus) &&
                event.detail.visit.url.pathname !== window.location.pathname
            ) {
                return window.confirm(
                    'Leave this step without saving? Browser recovery cannot restore unsaved metadata text.',
                );
            }
        });
    }, [isPAR, store]);

    useEffect(
        () =>
            router.on('before', (event) => {
                if (
                    shouldPersistReportRecovery(store.getState().draftStatus) &&
                    !window.confirm(
                        `You have unsaved ${documentLabel} changes. Leave this page?`,
                    )
                ) {
                    event.preventDefault();
                }
            }),
        [documentLabel, store],
    );

    const markSubmissionComplete = () => {
        if (isPAR) {
            setPARValidation([]);
        }

        setDraftError(null);
        setDraftStatus('saved');

        if (effectiveRecoveryKey) {
            removeBrowserRecovery(effectiveRecoveryKey);
        }

        const currentId = store.getState().stepData[
            REPORT_STEP_IDS.details
        ] as ReportDetailsData;

        if (isPAR && recoveryScope && currentId.researchId) {
            removeBrowserRecovery(
                reportRecoveryKey({
                    ...recoveryScope,
                    draftId: currentId.researchId,
                }),
            );
        }
    };

    const restorePendingRecovery = (
        resolutions: Record<string, ReportRecoveryConflictChoice>,
    ) => {
        if (!pendingRecovery) {
            return;
        }

        const currentState = store.getState();
        const remoteStepData = currentState.stepData;
        let stepData = mergeReportRecoveryStepData(
            pendingRecovery.snapshot.baseStepData,
            pendingRecovery.snapshot.stepData,
            remoteStepData,
            reportWorkflow.recovery.fields,
            resolutions,
            reportWorkflow.recovery.omittedKeys,
        ).stepData;
        const recoveredDetails = stepData[
            REPORT_STEP_IDS.details
        ] as ReportDetailsData;

        if (
            recoveredDetails.parPdfWasReplaced &&
            !(stepData[REPORT_STEP_IDS.aiMetadata] as ReportAIMetadataData)
                .manualMetadataFileId &&
            !(stepData[REPORT_STEP_IDS.aiMetadata] as ReportAIMetadataData)
                .aiAnalysisCompleted
        ) {
            stepData = stalePARAiStepData(stepData);
        }

        stepData[REPORT_STEP_IDS.details] = {
            ...recoveredDetails,
            browserRecoveryRestored: !recoveredDetails.uploadedFileName,
        } satisfies ReportDetailsData;

        if (isPAR) {
            const metadata = stepData[
                REPORT_STEP_IDS.aiMetadata
            ] as ReportAIMetadataData;
            stepData[REPORT_STEP_IDS.aiMetadata] = {
                ...metadata,
                extractedMetadata: {
                    ...metadata.extractedMetadata,
                    title: recoveredDetails.reportTitle,
                    abstract: recoveredDetails.reportDescription,
                },
            } satisfies ReportAIMetadataData;
        }

        const recoveredStep = config.steps.some(
            (step) => step.id === pendingRecovery.snapshot.activeStepId,
        )
            ? pendingRecovery.snapshot.activeStepId
            : (config.defaultStartStepId ?? config.steps[0].id);
        const aiIndex = config.steps.findIndex(
            (step) => step.id === REPORT_STEP_IDS.aiMetadata,
        );
        const activeStep =
            isPAR &&
            !(stepData[REPORT_STEP_IDS.aiMetadata] as ReportAIMetadataData)
                .manualMetadataFileId &&
            !(stepData[REPORT_STEP_IDS.aiMetadata] as ReportAIMetadataData)
                .aiAnalysisCompleted &&
            config.steps.findIndex((step) => step.id === recoveredStep) >
                aiIndex
                ? REPORT_STEP_IDS.aiMetadata
                : recoveredStep;

        recoveryBaseStepData.current = remoteStepData;
        currentState.hydrate(
            stepData,
            activeStep,
            currentState.completedStepIds,
        );
        editRevision.current += 1;
        setDraftError(null);
        setDraftStatus('unsaved');
        setPendingRecovery(null);
    };

    const discardPendingRecovery = () => {
        if (!pendingRecovery) {
            return;
        }

        removeBrowserRecovery(pendingRecovery.key);

        if (effectiveRecoveryScope) {
            removeBrowserRecovery(
                legacyReportRecoveryKey(effectiveRecoveryScope),
            );
        }

        setPendingRecovery(null);
    };

    const goNext = () => {
        if (parWriteLock.isPending()) {
            return;
        }

        const nextStep = config.steps[activeStepIndex + 1];

        if (nextStep && validateStep()) {
            markStepComplete(activeStep.id);
            setActiveStep(nextStep.id);
        }
    };

    const applyBackendErrors = (
        backendErrors: Record<string, string[] | string>,
        stayOnStep = false,
    ) => {
        const grouped = new Map<UploadStepId, FieldErrors>();

        for (const [key, value] of Object.entries(backendErrors)) {
            const match = key.match(/^sections\.([^.]+)\.(.+)$/u);
            const stepId = match?.[1] as UploadStepId | undefined;

            if (!stepId || !config.steps.some((step) => step.id === stepId)) {
                continue;
            }

            const field = match?.[2]?.split('.')[0] ?? 'root';
            const message = Array.isArray(value) ? value.join(' ') : value;
            grouped.set(stepId, {
                ...(grouped.get(stepId) ?? {}),
                [field]: { type: 'server', message },
            });
        }

        for (const [stepId, errors] of grouped) {
            setValidationErrors(stepId, errors);
        }

        const firstInvalidStep = config.steps.find((step) =>
            grouped.has(step.id),
        );

        if (firstInvalidStep && !stayOnStep) {
            setActiveStep(firstInvalidStep.id);
        }
    };

    const retainPARValidation = (
        error: unknown,
        submitted: UploadWizardState['stepData'],
        stage: 'draft' | 'submit' | 'file',
    ) => {
        if (isPAR && error instanceof ApiError && error.status === 422) {
            const current = store.getState();
            const issues = reconcilePARServerErrors(
                normalizePARServerErrors(error.errors, submitted),
                submitted,
                current.stepData,
            ).map((issue) => ({ ...issue, stage }));
            setPARValidation((previous) => [
                ...previous.filter((issue) => issue.stage !== stage),
                ...issues,
            ]);
            const first = config.steps
                .filter((step) => !config.lockedStepIds?.includes(step.id))
                .flatMap((step) =>
                    issues.filter((issue) => issue.step === step.id),
                )[0];

            if (
                stage === 'draft' &&
                current.activeStepId !== REPORT_STEP_IDS.review &&
                first?.step
            ) {
                setActiveStep(first.step);
                setValidationFocus({ step: first.step, path: first.path });
            } else {
                setValidationFocus({ step: current.activeStepId });
            }
        }

        throw error;
    };

    const onWizardPage = () =>
        mounted.current && window.location.pathname === pageAtMount.current;

    const ensureWizardPage = () => {
        if (!onWizardPage()) {
            throw new Error(
                'The report page was closed before the next request started.',
            );
        }
    };

    const checkpoint = (
        result: AgencyResearchRecord,
        revisionAtSave: number,
        keepLocal = false,
        keepBase = false,
    ) => {
        if (isPAR) {
            ensureWizardPage();
        }

        const current = store.getState();
        const before = current.stepData[
            REPORT_STEP_IDS.details
        ] as ReportDetailsData;
        const previousScope = recoveryScope
            ? {
                  ...recoveryScope,
                  draftId: before.researchId ?? initialResearchId ?? null,
              }
            : null;
        const savedScope = recoveryScope
            ? { ...recoveryScope, draftId: String(result.id) }
            : null;
        const hydrated = reportWorkflow.hydrate(result, agencyName);
        const localMetadata = current.stepData[REPORT_STEP_IDS.aiMetadata] as
            | ReportAIMetadataData
            | undefined;

        if (
            isPAR &&
            localMetadata?.analysisSourceFileId &&
            localMetadata.analysisSourceFileId ===
                hydrated.details.uploadedFileId
        ) {
            hydrated.aiMetadata = {
                ...localMetadata,
                manualMetadataFileId: hydrated.aiMetadata.manualMetadataFileId,
                extractedMetadata: hydrated.aiMetadata.extractedMetadata,
                selectedPublicMetadata:
                    hydrated.aiMetadata.selectedPublicMetadata,
            };
        }

        hydrated.details.lastWizardStep = current.activeStepId;
        const savedStepData = workflowStepData(hydrated);

        if (!keepBase) {
            recoveryBaseStepData.current = savedStepData;
        }

        const hasNewerEdits =
            keepLocal || revisionAtSave !== editRevision.current;

        if (hasNewerEdits) {
            setStepDataInStore(REPORT_STEP_IDS.details, {
                ...before,
                researchId: String(result.id),
                serverUpdatedAt: keepBase
                    ? before.serverUpdatedAt
                    : (result.updated_at ?? null),
                serverDraftVersion: keepBase
                    ? before.serverDraftVersion
                    : (result.report_detail?.draft_version ?? null),
            } satisfies ReportDetailsData);
        } else {
            current.hydrate(
                savedStepData,
                current.activeStepId,
                current.completedStepIds,
            );
        }

        if (savedScope) {
            const key = reportRecoveryKey(savedScope);
            const previousKey = previousScope
                ? reportRecoveryKey(previousScope)
                : null;
            const persisted =
                hasNewerEdits &&
                persistReportRecovery(
                    savedScope,
                    store.getState(),
                    recoveryBaseStepData.current,
                    reportWorkflow.recovery.fields,
                    reportWorkflow.recovery.omittedKeys,
                );

            if (!hasNewerEdits) {
                removeBrowserRecovery(key);
            }

            if (
                previousKey &&
                previousKey !== key &&
                (!hasNewerEdits || persisted)
            ) {
                removeBrowserRecovery(previousKey);
            }
        }

        const path = buildUploadDraftPath(config, result.id);

        if (
            path &&
            mounted.current &&
            window.location.pathname === pageAtMount.current
        ) {
            window.history.replaceState(window.history.state, '', path);
            pageAtMount.current = path;
        }

        setDraftSavedAt(
            new Intl.DateTimeFormat(undefined, {
                hour: 'numeric',
                minute: '2-digit',
            }).format(new Date()),
        );
        setDraftStatus(hasNewerEdits ? 'unsaved' : 'saved');
    };

    const parKey = () => {
        const key = effectiveRecoveryScope
            ? parRetryStorageKey(
                  reportRecoveryKey({
                      ...effectiveRecoveryScope,
                      draftId: null,
                  }),
              )
            : null;
        let stored: string | null = null;

        if (key) {
            try {
                stored = window.sessionStorage.getItem(key);
            } catch {
                // The in-memory key still handles retries within this mount.
            }
        }

        const recoveredAfterReload =
            parCreationKey.current === null && stored !== null;
        parCreationKey.current ??= stored ?? newPARCreationKey();

        if (key) {
            try {
                window.sessionStorage.setItem(key, parCreationKey.current);
            } catch {
                // Storage can be unavailable in private sessions.
            }
        }

        return {
            storageKey: key,
            value: parCreationKey.current,
            recoveredAfterReload,
        };
    };

    const saveCheckpoint = async (
        options: {
            terminalRequest?: number;
            selectedFileName?: string;
            overrides?: Parameters<UploadWizardStepProps['saveDraft']>[0];
        } = {},
    ): Promise<AgencyResearchRecord> => {
        if (isPAR && pendingPARReplacement.current) {
            throw new Error(
                'Check the outcome of the previous PDF replacement from Document Details first.',
            );
        }

        const revision = editRevision.current;
        const current = store.getState();
        const data = reportWorkflow.buildData(current.stepData);
        data.details = {
            ...data.details,
            agency: agencyName || data.details.agency,
            lastWizardStep: current.activeStepId,
            uploadedFileName:
                data.details.uploadedFileName ?? options.selectedFileName,
        };
        setDraftError(null);
        setDraftStatus('saving');

        if (isPAR && initialResearchId && !data.details.researchId) {
            throw new Error(
                'Reload the saved report before attempting another write.',
            );
        }

        if (isPAR && !data.details.researchId) {
            const key = parKey();
            const { record, replayed } = await createPARWithRetryKey(
                reportWorkflow.mapPayload(data),
                key.value,
            ).catch((error: unknown) =>
                retainPARValidation(error, current.stepData, 'draft'),
            );
            requirePARRecord(record);
            const conflict =
                replayed &&
                (key.recoveredAfterReload ||
                    record.report_detail?.draft_version !== 1 ||
                    record.status !== 'draft');
            checkpoint(record, revision, replayed, conflict);

            if (
                key.storageKey &&
                mounted.current &&
                pageAtMount.current === buildUploadDraftPath(config, record.id)
            ) {
                try {
                    window.sessionStorage.removeItem(key.storageKey);
                } catch {
                    // The recovered server draft remains authoritative.
                }
            }

            if (conflict) {
                throw parDraftConflict();
            }

            setPARValidation((previous) =>
                previous.filter((issue) => issue.stage !== 'draft'),
            );

            if (replayed) {
                // A retry may contain edits made after the first successful create.
                return saveCheckpoint(options);
            }

            return record;
        }

        const record = await reportWorkflow
            .saveDraft(data, options.overrides)
            .catch((error: unknown) => {
                if (isPAR && uncertainWrite(error)) {
                    parSaveUnconfirmed.current = true;

                    throw new Error(
                        'The previous draft save could not be confirmed. Reload the report to review the saved version before retrying.',
                    );
                }

                return retainPARValidation(error, current.stepData, 'draft');
            });

        if (isPAR) {
            requirePARRecord(record, Number(data.details.researchId));
            setPARValidation((previous) =>
                previous.filter((issue) => issue.stage !== 'draft'),
            );
        }

        if (
            options.terminalRequest === undefined ||
            options.terminalRequest === saveRequest.current
        ) {
            checkpoint(record, revision);
        }

        return record;
    };

    const runPARWrite = <T,>(operation: () => Promise<T>) =>
        parWriteLock.run(async () => {
            if (parConflict.current) {
                throw parDraftConflict();
            }

            if (parSaveUnconfirmed.current) {
                throw new Error(
                    'Reload the report to review the saved version before retrying.',
                );
            }

            try {
                return await operation();
            } catch (error) {
                if (error instanceof ApiError && error.status === 409) {
                    parConflict.current = true;
                }

                if (
                    store.getState().draftStatus === 'saving' ||
                    parConflict.current
                ) {
                    setDraftError(
                        parWriteMessage(
                            error,
                            'Unable to save the report draft.',
                        ),
                    );
                    setDraftStatus('error');
                }

                // Persist synchronously for errors and navigation, even before React effects run.
                const currentDetails = store.getState().stepData[
                    REPORT_STEP_IDS.details
                ] as ReportDetailsData;

                if (
                    onWizardPage() &&
                    recoveryScope &&
                    editRevision.current > 0
                ) {
                    persistReportRecovery(
                        {
                            ...recoveryScope,
                            draftId: currentDetails.researchId ?? null,
                        },
                        store.getState(),
                        recoveryBaseStepData.current,
                        reportWorkflow.recovery.fields,
                        reportWorkflow.recovery.omittedKeys,
                    );
                }

                throw error;
            }
        });

    const writePARSupportingFile: NonNullable<
        UploadWizardStepProps['writePARSupportingFile']
    > = async (change) => {
        const setAttachmentStatus = (
            uploadError: string | null,
            highlightId?: string,
        ) => {
            if (!onWizardPage()) {
                return;
            }

            const current = store.getState().stepData[
                REPORT_STEP_IDS.highlights
            ] as ReportHighlightsData;
            setStepDataInStore(REPORT_STEP_IDS.highlights, {
                ...current,
                ...(highlightId ? { highlightId } : {}),
                uploadError,
            } satisfies ReportHighlightsData);
        };

        try {
            await runPARWrite(async () => {
                if (
                    pendingPARSubmission.current ||
                    pendingPARReplacement.current ||
                    pendingPARUpload.current
                ) {
                    throw new Error(
                        'Check the outcome of the previous report request before changing supporting files.',
                    );
                }

                setAttachmentStatus(null);

                if ('file' in change) {
                    const report = await saveCheckpoint();
                    const highlightId = report.report_highlights?.[0]?.id;

                    if (!highlightId) {
                        throw new Error(
                            'Save the highlight before uploading files.',
                        );
                    }

                    // Keep the confirmed highlight identity even if the attachment is rejected.
                    setAttachmentStatus(null, String(highlightId));
                    const draftVersion = report.report_detail?.draft_version;

                    if (draftVersion == null) {
                        throw parDraftConflict();
                    }

                    await applyPARSupportingFileWrite(
                        store,
                        { researchId: String(report.id), draftVersion },
                        async () => {
                            const added = await uploadReportHighlightFile(
                                report.id,
                                highlightId,
                                change.file,
                                draftVersion,
                            );

                            return {
                                added,
                                draftVersion: added.draftVersion,
                                updatedAt: added.draftUpdatedAt,
                            };
                        },
                        ensureWizardPage,
                    );
                } else {
                    const details = store.getState().stepData[
                        REPORT_STEP_IDS.details
                    ] as ReportDetailsData;
                    const { researchId, serverDraftVersion: draftVersion } =
                        details;

                    if (!researchId || draftVersion == null) {
                        throw parDraftConflict();
                    }

                    await applyPARSupportingFileWrite(
                        store,
                        { researchId, draftVersion },
                        async () => {
                            const response = await removeReportFile(
                                researchId,
                                change.removeId,
                                draftVersion,
                            );

                            return {
                                removedId: change.removeId,
                                draftVersion: response?.draft_version,
                                updatedAt: response?.draft_updated_at,
                            };
                        },
                        ensureWizardPage,
                    );
                }
            });
        } catch (error) {
            setAttachmentStatus(
                parWriteMessage(error, 'Unable to update the supporting file.'),
            );
        }
    };

    const saveDraft: UploadWizardStepProps['saveDraft'] = async (overrides) => {
        if (isPAR) {
            await runPARWrite(async () => {
                if (pendingPARSubmission.current) {
                    throw new Error(
                        'Check the outcome of the previous submission from the Review step first.',
                    );
                }

                await saveCheckpoint({ overrides });
            });

            return true;
        }

        const requestId = ++saveRequest.current;

        try {
            await saveCheckpoint({ terminalRequest: requestId });

            return requestId === saveRequest.current;
        } catch (error) {
            if (requestId === saveRequest.current) {
                setDraftError(
                    apiMessage(error, 'Unable to save the report draft.'),
                );
                setDraftStatus('error');

                if (effectiveRecoveryScope && editRevision.current > 0) {
                    persistReportRecovery(
                        effectiveRecoveryScope,
                        store.getState(),
                        recoveryBaseStepData.current,
                        reportWorkflow.recovery.fields,
                        reportWorkflow.recovery.omittedKeys,
                    );
                }
            }

            throw error;
        }
    };

    const patchPDF = (fields: Partial<ReportDetailsData>) => {
        const current = store.getState();
        const details = current.stepData[
            REPORT_STEP_IDS.details
        ] as ReportDetailsData;
        setStepDataInStore(REPORT_STEP_IDS.details, { ...details, ...fields });

        if (
            fields.uploadStatus === 'uploaded' &&
            fields.uploadedFileId &&
            !fields.uploadError
        ) {
            setPARValidation((previous) =>
                previous.filter((issue) => issue.stage !== 'file'),
            );
        }

        if (
            fields.uploadStatus === 'uploaded' &&
            current.validationErrors.details?.uploadedFile
        ) {
            const errors = { ...current.validationErrors.details };
            delete errors.uploadedFile;
            setValidationErrors(REPORT_STEP_IDS.details, errors);
        }
    };

    const refreshPDF = async (
        draft: AgencyResearchRecord,
        keepPendingIfMissing = false,
    ) => {
        const remote = requirePARRecord(
            await getAgencyResearch(draft.id),
            draft.id,
        );
        const details = reportWorkflow.hydrate(remote, agencyName).details;
        const matchingUpload =
            pendingPARUploadOperation.current &&
            remote.files?.some(
                (file) =>
                    String(file.id) === details.uploadedFileId &&
                    file.metadata?.par_initial_upload?.operation_id ===
                        pendingPARUploadOperation.current,
            ) &&
            (remote.report_detail?.draft_version ?? -1) ===
                (draft.report_detail?.draft_version ?? 0) + 1 &&
            remote.status === 'draft';

        if (!sameDraftCheckpoint(draft, remote) && !matchingUpload) {
            throw parDraftConflict();
        }

        patchPDF({
            uploadedFile: null,
            uploadedFileId: details.uploadedFileId,
            uploadedFileName: details.uploadedFileName,
            uploadedFileType: details.uploadedFileType,
            uploadedFileSize: details.uploadedFileSize,
            uploadStatus: details.uploadStatus,
            parMainPdfCanReplace: details.parMainPdfCanReplace,
            parPdfWasReplaced: details.parPdfWasReplaced,
        });

        patchPDF({
            serverUpdatedAt: remote.updated_at ?? null,
            serverDraftVersion: remote.report_detail?.draft_version ?? null,
        });

        if (details.uploadedFileId || !keepPendingIfMissing) {
            pendingPARUpload.current = null;
            pendingPARUploadOperation.current = null;
        }

        return Boolean(details.uploadedFileId);
    };

    const adoptPARReplacement = (result: PARMainPdfState) => {
        const current = store.getState();
        const details: Partial<ReportDetailsData> = {
            uploadedFile: null,
            uploadedFileId: String(result.file.id),
            uploadedFileName: result.file.name,
            uploadedFileSize: result.file.size,
            uploadedFileType: result.file.type ?? undefined,
            uploadStatus: 'uploaded',
            uploadError: null,
            serverUpdatedAt: result.updated_at,
            serverDraftVersion: result.draft_version,
            parMainPdfCanReplace: result.can_replace,
            parPdfWasReplaced: true,
        };
        const base = recoveryBaseStepData.current;
        patchPDF(details);
        const cleared = stalePARAiStepData(current.stepData);

        for (const step of [
            REPORT_STEP_IDS.aiMetadata,
            REPORT_STEP_IDS.papClassification,
            REPORT_STEP_IDS.sdgTagging,
        ]) {
            setStepDataInStore(step, cleared[step] ?? {});
        }

        recoveryBaseStepData.current = stalePARAiStepData({
            ...base,
            [REPORT_STEP_IDS.details]: {
                ...base[REPORT_STEP_IDS.details],
                ...details,
            },
        });
    };

    const replacePARPdf = (file: File) =>
        runPARWrite(async () => {
            const current = store.getState().stepData[
                REPORT_STEP_IDS.details
            ] as ReportDetailsData;
            const id = current.researchId;

            if (
                !id ||
                !current.uploadedFileId ||
                !current.parMainPdfCanReplace ||
                pendingPARUpload.current ||
                pendingPARSubmission.current
            ) {
                throw new Error(
                    'Reload the saved report before replacing its PDF.',
                );
            }

            const read = () => getPARMainPdf(id);

            try {
                patchPDF({ uploadError: null });
                const remote = await read();
                const prior = pendingPARReplacement.current;

                if (
                    prior &&
                    remote.file.operation_id === prior.operation &&
                    remote.file.id !== prior.fileId &&
                    remote.draft_version === prior.version + 1
                ) {
                    pendingPARReplacement.current = null;
                    adoptPARReplacement(remote);

                    return;
                }

                const expected = {
                    fileId: Number(current.uploadedFileId),
                    version: current.serverDraftVersion ?? 0,
                };

                if (
                    remote.file.id !== expected.fileId ||
                    remote.draft_version !== expected.version ||
                    !remote.can_replace
                ) {
                    throw parDraftConflict();
                }

                ensureWizardPage();
                const operation = newPARCreationKey();
                pendingPARReplacement.current = { operation, ...expected };
                const result = await confirmPARReplacement(
                    expected,
                    operation,
                    read,
                    () =>
                        replacePARMainPdf(
                            id,
                            file,
                            expected.version,
                            expected.fileId,
                            operation,
                        ).catch((error: unknown) =>
                            retainPARValidation(
                                error,
                                store.getState().stepData,
                                'file',
                            ),
                        ),
                    () =>
                        patchPDF({
                            uploadError:
                                'Checking the saved report to confirm the replacement.',
                        }),
                );
                pendingPARReplacement.current = null;
                adoptPARReplacement(result);
            } catch (error) {
                if (!uncertainWrite(error)) {
                    pendingPARReplacement.current = null;
                }

                patchPDF({
                    uploadError: parWriteMessage(
                        error,
                        'The replacement could not be confirmed. Check the saved report before retrying.',
                    ),
                });

                throw error;
            }
        });

    const uploadPARPdf = (file: File) =>
        runPARWrite(async () => {
            let saved = false;
            let uploadConfirmed = false;

            try {
                if (pendingPARSubmission.current) {
                    throw new Error(
                        'Check the outcome of the previous submission from the Review step first.',
                    );
                }

                if (pendingPARUpload.current) {
                    saved = true;
                    patchPDF({
                        uploadStatus: 'uploading',
                        uploadError:
                            'Unable to confirm the upload result. Checking the saved report.',
                    });

                    if (await refreshPDF(pendingPARUpload.current)) {
                        patchPDF({
                            uploadError:
                                'A PDF is already attached. The saved PDF was kept.',
                        });

                        return;
                    }
                }

                const before = store.getState().stepData[
                    REPORT_STEP_IDS.details
                ] as ReportDetailsData;

                if (before.uploadedFileId) {
                    patchPDF({
                        uploadError:
                            'A PDF is already attached. The saved PDF was kept.',
                    });

                    return;
                }

                patchPDF({
                    uploadStatus: 'uploading',
                    uploadError: null,
                    browserRecoveryRestored: false,
                });
                const draft = await saveCheckpoint({
                    selectedFileName: file.name,
                });
                saved = true;
                ensureWizardPage();

                if (
                    reportWorkflow.hydrate(draft, agencyName).details
                        .uploadedFileId
                ) {
                    await refreshPDF(draft);
                    patchPDF({
                        uploadError:
                            'A PDF is already attached. The saved PDF was kept.',
                    });

                    return;
                }

                patchPDF({ uploadStatus: 'uploading' });
                const operationId = newPARCreationKey();
                pendingPARUpload.current = draft;
                pendingPARUploadOperation.current = operationId;
                const outcome = await attemptPARPdf(
                    () =>
                        uploadReportFile(
                            draft.id,
                            file,
                            'project-accomplishment',
                            draft.report_detail?.draft_version ?? 0,
                            operationId,
                        ).catch((error: unknown) =>
                            retainPARValidation(
                                error,
                                store.getState().stepData,
                                'file',
                            ),
                        ),
                    () => refreshPDF(draft, true),
                    (fileRecord) => {
                        uploadConfirmed = true;
                        patchPDF({
                            uploadedFile: null,
                            uploadedFileId: fileRecord.id,
                            uploadedFileName: fileRecord.name,
                            uploadedFileType: fileRecord.type,
                            uploadedFileSize: fileRecord.size,
                            uploadStatus: 'uploaded',
                            uploadError: null,
                            browserRecoveryRestored: false,
                            serverDraftVersion:
                                fileRecord.draftVersion ??
                                draft.report_detail?.draft_version ??
                                null,
                            serverUpdatedAt:
                                fileRecord.draftUpdatedAt ??
                                draft.updated_at ??
                                null,
                        });
                    },
                    () =>
                        patchPDF({
                            uploadStatus: 'uploading',
                            uploadError:
                                'Unable to confirm the upload result. Checking the saved report.',
                        }),
                    () => {
                        pendingPARUpload.current = null;
                        pendingPARUploadOperation.current = null;
                    },
                );

                if (outcome === 'reconciled') {
                    patchPDF({
                        uploadError:
                            'The saved report has an active PDF. Check its filename before continuing.',
                    });
                }
            } catch (error) {
                const current = store.getState().stepData[
                    REPORT_STEP_IDS.details
                ] as ReportDetailsData;
                const serverMessage = parWriteMessage(
                    error,
                    'Please try selecting the file again.',
                );
                const conflict =
                    error instanceof ApiError && error.status === 409;
                patchPDF({
                    uploadStatus: current.uploadedFileId ? 'uploaded' : 'error',
                    uploadError: conflict
                        ? serverMessage
                        : uploadConfirmed
                          ? `PDF uploaded. Unable to refresh the saved report. ${serverMessage}`
                          : pendingPARUpload.current
                            ? `Unable to confirm the upload result. Select the PDF again to check the saved report. ${serverMessage}`
                            : saved
                              ? `Draft saved. PDF upload failed. You can retry the upload. ${serverMessage}`
                              : serverMessage,
                });

                throw error;
            }
        });

    const submitPAR = () =>
        runPARWrite(async () => {
            if (
                !pendingPARSubmission.current &&
                requireCurrentPARAnalysis(REPORT_STEP_IDS.review) !==
                    REPORT_STEP_IDS.review
            ) {
                setActiveStep(REPORT_STEP_IDS.aiMetadata);

                throw new Error(
                    'Verify AI extraction for the current PDF before submitting this PAR.',
                );
            }

            let saved = Boolean(pendingPARSubmission.current);

            try {
                return await attemptPARSubmission(
                    pendingPARSubmission.current,
                    async () => {
                        const revision = editRevision.current;
                        const draft = await saveCheckpoint();
                        saved = true;
                        ensureWizardPage();

                        if (revision !== editRevision.current) {
                            throw new Error(
                                'The form changed while it was being saved. Review the changes and submit again.',
                            );
                        }

                        return draft;
                    },
                    getAgencyResearch,
                    (draft) => {
                        const submitted = workflowStepData(
                            reportWorkflow.hydrate(draft, agencyName),
                        );

                        return submitAgencyResearch(draft.id, undefined, {
                            expectedUpdatedAt: draft.updated_at ?? null,
                            expectedDraftVersion:
                                draft.report_detail?.draft_version ?? null,
                        }).catch((error: unknown) =>
                            retainPARValidation(error, submitted, 'submit'),
                        );
                    },
                    (pending) => {
                        pendingPARSubmission.current = pending;
                    },
                );
            } catch (error) {
                if (
                    !saved ||
                    (error instanceof ApiError && error.status === 409)
                ) {
                    throw error;
                }

                const summary = pendingPARSubmission.current
                    ? 'The report was saved. Submission could not be confirmed. Retry to check its status.'
                    : 'The report was saved, but submission was not completed.';
                const message = `${summary} ${apiMessage(error, 'Check the saved report before trying again.')}`;

                throw new ApiError(
                    message,
                    error instanceof ApiError ? error.status : 503,
                    error instanceof ApiError ? error.errors : {},
                );
            }
        });

    if (state.draftStatus === 'loading') {
        return (
            <div className="rounded-[14px] border border-[#e5e7eb] bg-white p-10 text-center text-sm text-[#6a7282] shadow-sm">
                Loading the saved {documentLabel} draft&hellip;
            </div>
        );
    }

    if (pendingRecovery) {
        return (
            <ReportRecoveryPrompt
                documentLabel={documentLabel}
                conflicts={pendingRecovery.comparison.conflicts}
                requiresReview={pendingRecovery.comparison.requiresReview}
                onRestore={restorePendingRecovery}
                onDiscard={discardPendingRecovery}
            />
        );
    }

    return (
        <UploadWizardLayout
            config={config}
            state={state}
            onStepSelect={selectStep}
            validationCounts={
                isPAR
                    ? Object.fromEntries(
                          config.steps.map((step) => [
                              step.id,
                              new Set(
                                  parValidation
                                      .filter((issue) => issue.step === step.id)
                                      .map((issue) => issue.path),
                              ).size,
                          ]),
                      )
                    : undefined
            }
        >
            <div ref={wizardFields}>
                {isPAR && (
                    <PARValidationSummary
                        steps={config.steps}
                        lockedSteps={config.lockedStepIds}
                        issues={parValidation}
                        onIssue={(issue) => {
                            if (
                                !issue.step ||
                                parWriteLock.isPending() ||
                                config.lockedStepIds?.includes(issue.step)
                            ) {
                                return;
                            }

                            setActiveStep(
                                requireCurrentPARAnalysis(issue.step),
                            );
                            setValidationFocus({
                                step: issue.step,
                                path: issue.path,
                            });
                        }}
                    />
                )}
                <StepComponent
                    key={
                        isPAR && activeStep.id === REPORT_STEP_IDS.aiMetadata
                            ? (
                                  state.stepData[
                                      REPORT_STEP_IDS.details
                                  ] as ReportDetailsData
                              ).uploadedFileId
                            : undefined
                    }
                    config={config}
                    step={activeStep}
                    stepIndex={activeStepIndex}
                    totalSteps={config.steps.length}
                    state={state}
                    stepData={activeStepData}
                    setStepData={setActiveStepData}
                    setWorkflowStepData={setWorkflowStepData}
                    goBack={goBack}
                    goNext={goNext}
                    goToStep={selectStep}
                    saveDraft={saveDraft}
                    uploadPARPdf={isPAR ? uploadPARPdf : undefined}
                    replacePARPdf={isPAR ? replacePARPdf : undefined}
                    writePARSupportingFile={
                        isPAR ? writePARSupportingFile : undefined
                    }
                    patchPARAiEvidence={isPAR ? patchPARAiEvidence : undefined}
                    submitPAR={isPAR ? submitPAR : undefined}
                    applyBackendErrors={applyBackendErrors}
                    markSubmissionComplete={markSubmissionComplete}
                    errors={
                        isPAR
                            ? parFields
                            : (state.validationErrors[activeStep.id] ?? {})
                    }
                    parIssues={isPAR ? currentPARIssues : undefined}
                />
            </div>

            {!activeStep.hideNavigation ? (
                <UploadNavigation
                    currentStepNumber={activeStepIndex + 1}
                    totalSteps={config.steps.length}
                    canGoBack={activeStepIndex > 0}
                    canGoNext={activeStepIndex < config.steps.length - 1}
                    draftSavedAt={state.draftSavedAt}
                    draftStatus={state.draftStatus}
                    draftError={state.draftError}
                    nextLabel={activeStep.nextLabel}
                    onBack={goBack}
                    onNext={goNext}
                    onSaveDraft={() => {
                        void saveDraft().catch(() => undefined);
                    }}
                />
            ) : null}
        </UploadWizardLayout>
    );
}
