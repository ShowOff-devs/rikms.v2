import { Brain, CheckCircle2, Sparkles } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import ReportStepLayout from '@/components/upload/reports/ReportStepLayout';
import MetadataLivePreview from '@/components/upload/shared/MetadataLivePreview';
import MetadataSectionCard from '@/components/upload/shared/MetadataSectionCard';
import {
    InlineFieldError,
    RequiredIndicator,
} from '@/components/upload/shared/ReportFieldFeedback';
import {
    getAgencyAiResults,
    processAgencyAiResults,
    waitForAgencyAiProcessing,
} from '@/lib/agency/agency-ai-results-service';
import type { AgencyAiProcessingRun } from '@/lib/agency/agency-ai-results-service';
import { apiMessage } from '@/lib/api-client';
import {
    REPORT_STEP_IDS,
    metadataFieldLabels,
} from '@/lib/upload/report-workflow';
import {
    runReportMetadataExtraction,
    verifiedPARAnalysisFromResults,
} from '@/lib/upload/services/report-upload-service';
import type {
    ReportAIMetadataData,
    ReportDetailsData,
    ReportMetadataKey,
} from '@/types/upload/reportWorkflow';
import type { UploadWizardStepProps } from '@/types/uploadWizard';

const metadataKeys = Object.keys(metadataFieldLabels) as ReportMetadataKey[];

export default function ReportMetadataStep(props: UploadWizardStepProps) {
    const {
        state,
        stepData,
        setStepData,
        errors,
        patchPARAiEvidence,
        saveDraft,
    } = props;
    const isPAR = props.config.type === 'project-accomplishment';
    const details = state.stepData[
        REPORT_STEP_IDS.details
    ] as ReportDetailsData;
    const metadata = stepData as ReportAIMetadataData;
    const data = isPAR
        ? {
              ...metadata,
              extractedMetadata: {
                  ...metadata.extractedMetadata,
                  title: details.reportTitle,
                  abstract: details.reportDescription,
              },
          }
        : metadata;
    const [isRunning, setIsRunning] = useState(false);
    const [analysisError, setAnalysisError] = useState<string | null>(null);
    const [isQueued, setIsQueued] = useState(false);
    const processingController = useRef<AbortController | null>(null);
    const parTrigger = useRef<AbortController | null>(null);
    const [tracked, setTracked] = useState<AgencyAiProcessingRun | null>(null);
    const [check, setCheck] = useState(0);
    const [fallback, setFallback] = useState<{
        id: number;
        checksum: string;
        state: string;
    } | null>(null);
    const [manualReason, setManualReason] = useState('');
    const [manualVerified, setManualVerified] = useState(false);
    const manual =
        isPAR &&
        Boolean(data.manualMetadataFileId) &&
        data.manualMetadataFileId === details.uploadedFileId;

    useEffect(() => {
        if (
            !isPAR ||
            !details.researchId ||
            !details.uploadedFileId ||
            !patchPARAiEvidence
        ) {
            return;
        }

        const { researchId, uploadedFileId } = details;
        const controller = new AbortController();
        const signal = controller.signal;

        void (async () => {
            try {
                let results = await getAgencyAiResults(researchId, signal);

                if (signal.aborted) {
                    return;
                }

                const run = results.current_processing;

                if (run && String(run.file_id) !== uploadedFileId) {
                    throw new Error(
                        'The main PDF changed. Reload the draft to check the current file.',
                    );
                }

                setTracked(run ?? null);
                const setAvailability = (result: typeof results) => {
                    const file = result.authoritative_file;
                    const availability = result.manual_metadata_availability;
                    setFallback(
                        file &&
                            String(file.id) === uploadedFileId &&
                            availability
                            ? { ...file, state: availability }
                            : null,
                    );
                };
                setAvailability(results);

                if (run && ['queued', 'processing'].includes(run.status)) {
                    await waitForAgencyAiProcessing(researchId, run, {
                        signal,
                        onStatus: (current) => {
                            if (!signal.aborted) {
                                setTracked(current);
                            }
                        },
                    });
                    results = await getAgencyAiResults(researchId, signal);
                }

                if (signal.aborted) {
                    return;
                }

                setTracked(results.current_processing ?? null);
                setAvailability(results);
                const evidence = verifiedPARAnalysisFromResults(
                    details,
                    results,
                );

                if (evidence) {
                    patchPARAiEvidence(uploadedFileId, evidence);
                    setAnalysisError(null);
                } else if (results.current_processing?.status === 'completed') {
                    const resultState =
                        results.current_processing.metadata_result_state;
                    setAnalysisError(
                        resultState === 'missing'
                            ? 'The AI result for this PDF is missing. You can retry analysis.'
                            : resultState === 'unavailable'
                              ? 'The AI result store is unavailable. Check AI status when the service is back.'
                              : 'The stored result could not be verified. Check AI status or contact an administrator.',
                    );
                }
            } catch (error) {
                if (!signal.aborted) {
                    setAnalysisError(
                        apiMessage(error, 'Unable to check AI processing.'),
                    );
                }
            }
        })();

        return () => controller.abort();
    }, [check, details, isPAR, patchPARAiEvidence]);

    useEffect(
        () => () => {
            processingController.current?.abort();
            parTrigger.current?.abort();
        },
        [],
    );

    const updateAIMetadata = (updates: Partial<ReportAIMetadataData>) => {
        setStepData({
            ...data,
            ...updates,
        } satisfies ReportAIMetadataData);
    };

    const runAnalysis = async () => {
        if (isRunning) {
            return;
        }

        processingController.current?.abort();
        const controller = new AbortController();
        processingController.current = controller;
        setIsRunning(true);
        setIsQueued(false);
        setAnalysisError(null);
        updateAIMetadata({
            aiAnalysisStarted: true,
            extractionStatus: 'running',
            analysisMessage: null,
        });

        try {
            if (!details?.researchId) {
                throw new Error(
                    'Upload the report document before running metadata extraction.',
                );
            }

            const result = await runReportMetadataExtraction(
                details.researchId,
                details,
                controller.signal,
                () => setIsQueued(true),
                isPAR,
            );

            if (controller.signal.aborted) {
                return;
            }

            if (result.verifiedPARAnalysis) {
                updateAIMetadata(result.verifiedPARAnalysis);

                return;
            }

            setStepData({
                ...data,
                aiAnalysisStarted: true,
                aiAnalysisCompleted: true,
                extractionStatus: 'success',
                extractedMetadata: result.extractedMetadata,
                selectedPublicMetadata: result.selectedPublicMetadata,
                aiGeneratedFields: result.aiGeneratedFields,
                userEditedFields: [],
                metadataValidated: true,
                analysisMessage: result.analysisMessage,
            } satisfies ReportAIMetadataData);
        } catch (error) {
            if (controller.signal.aborted) {
                return;
            }

            setAnalysisError(
                apiMessage(error, 'Unable to run AI metadata extraction.'),
            );
            updateAIMetadata({
                extractionStatus: 'error',
                aiAnalysisCompleted: false,
                analysisMessage: apiMessage(
                    error,
                    'Unable to run AI metadata extraction.',
                ),
            });
        } finally {
            if (!controller.signal.aborted) {
                setIsRunning(false);
            }
        }
    };

    const checkOrStartPAR = async () => {
        if (parTrigger.current || !details.researchId) {
            return;
        }

        setAnalysisError(null);

        if (
            tracked &&
            !tracked.retryable &&
            ['queued', 'processing', 'completed'].includes(tracked.status)
        ) {
            setCheck((value) => value + 1);

            return;
        }

        const controller = new AbortController();
        parTrigger.current = controller;
        setIsRunning(true);

        try {
            const run = await processAgencyAiResults(
                details.researchId,
                controller.signal,
            );

            if (!controller.signal.aborted) {
                setTracked(run);
                setCheck((value) => value + 1);
            }
        } catch (error) {
            if (!controller.signal.aborted) {
                setAnalysisError(
                    apiMessage(error, 'Unable to queue AI processing.'),
                );
                setCheck((value) => value + 1);
            }
        } finally {
            parTrigger.current = null;

            if (!controller.signal.aborted) {
                setIsRunning(false);
            }
        }
    };

    const updateField = (key: ReportMetadataKey, value: string) => {
        const nextValue =
            key === 'keywords' || key === 'authors'
                ? value
                      .split(',')
                      .map((item) => item.trim())
                      .filter(Boolean)
                : value;

        updateAIMetadata({
            extractedMetadata: {
                ...data.extractedMetadata,
                [key]: nextValue,
            },
            userEditedFields: data.userEditedFields.includes(key)
                ? data.userEditedFields
                : [...data.userEditedFields, key],
            metadataValidated: true,
        });
    };

    const togglePublic = (key: ReportMetadataKey) => {
        updateAIMetadata({
            selectedPublicMetadata: data.selectedPublicMetadata.includes(key)
                ? data.selectedPublicMetadata.filter((item) => item !== key)
                : [...data.selectedPublicMetadata, key],
        });
    };

    const copySuggestion = (key: ReportMetadataKey) => {
        const suggestion = data.suggestions?.[key];

        if (suggestion === undefined) {
            return;
        }

        updateAIMetadata({
            extractedMetadata: { ...data.extractedMetadata, [key]: suggestion },
            aiGeneratedFields: [...new Set([...data.aiGeneratedFields, key])],
            aiAcceptedFields: data.aiAcceptedFields?.filter(
                (field) => field !== key,
            ),
            userEditedFields: data.userEditedFields.filter(
                (field) => field !== key,
            ),
        });
    };

    return (
        <ReportStepLayout
            {...props}
            icon={<Brain className="size-5" />}
            title="Auto-Detected Metadata"
            description="Use AI-assisted analysis to extract structured metadata, then review public display fields."
            tone="violet"
        >
            {isPAR && (
                <section className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3 text-sm">
                    <div>
                        <p>
                            Save your metadata before refreshing or leaving.
                            Browser recovery cannot restore unsaved metadata
                            text.
                        </p>
                        <p role="status" className="mt-1 text-xs">
                            {state.draftStatus === 'unsaved' ||
                            state.draftStatus === 'error'
                                ? 'Unsaved changes. '
                                : ''}
                            {details.serverUpdatedAt
                                ? `Last confirmed saved ${new Date(details.serverUpdatedAt).toLocaleString()}.`
                                : 'No confirmed draft save yet.'}
                        </p>
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={
                            state.draftStatus === 'saving' ||
                            state.draftStatus === 'loading'
                        }
                        onClick={() => void saveDraft().catch(() => undefined)}
                    >
                        Save Draft
                    </Button>
                </section>
            )}
            {!data.aiAnalysisCompleted && !manual ? (
                <div className="flex min-h-[360px] flex-col items-center justify-center rounded-[14px] border border-dashed border-[#ddd6fe] bg-[#f8f5ff] px-6 text-center">
                    <div className="flex size-16 items-center justify-center rounded-[18px] bg-[#ede9fe] text-[#7c3aed]">
                        <Sparkles className="size-8" />
                    </div>
                    <h3 className="mt-5 text-lg font-bold text-[#101828]">
                        Ready to Analyze Document
                    </h3>
                    <p className="mt-2 max-w-md text-sm leading-6 text-[#6a7282]">
                        AI will read the uploaded report and prepare editable
                        metadata sections for repository publication.
                    </p>
                    {details?.parPdfWasReplaced &&
                        !isRunning &&
                        data.analysisMessage && (
                            <p
                                role="status"
                                className="mt-2 max-w-md text-sm text-[#6a7282]"
                            >
                                {data.analysisMessage}
                            </p>
                        )}
                    {isPAR && tracked && (
                        <p role="status" className="mt-3 text-sm">
                            {tracked.status === 'queued'
                                ? 'Queued. Waiting for a worker.'
                                : tracked.status === 'processing'
                                  ? 'AI processing is in progress.'
                                  : tracked.status === 'stalled'
                                    ? 'AI processing stalled. You can retry.'
                                    : tracked.status === 'failed'
                                      ? 'AI processing failed. You can retry.'
                                      : tracked.status === 'completed'
                                        ? 'AI processing completed. Checking verified results.'
                                        : 'The AI run belongs to an older file.'}
                        </p>
                    )}
                    <Button
                        type="button"
                        className="mt-6 h-11 rounded-[14px] bg-[#7c3aed] px-5 text-white hover:bg-[#6d28d9]"
                        disabled={
                            isRunning ||
                            !details?.uploadedFileName ||
                            !details.researchId
                        }
                        data-validation-field="extractionStatus"
                        aria-invalid={
                            Boolean(errors.extractionStatus) || undefined
                        }
                        aria-describedby={
                            errors.extractionStatus
                                ? 'metadata-extraction-error'
                                : undefined
                        }
                        onClick={isPAR ? checkOrStartPAR : runAnalysis}
                    >
                        <Sparkles className="size-4" />
                        {isPAR
                            ? isRunning
                                ? 'Requesting AI processing...'
                                : tracked?.retryable
                                  ? 'Retry AI Analysis'
                                  : tracked
                                    ? 'Check AI Status'
                                    : 'Run AI Analysis'
                            : isRunning
                              ? isQueued
                                  ? 'Queued...'
                                  : 'Analyzing...'
                              : 'Run AI Analysis'}
                    </Button>
                    {analysisError ? (
                        <p className="mt-3 max-w-md text-xs font-semibold text-[#dc2626]">
                            {analysisError}
                        </p>
                    ) : null}
                    <InlineFieldError
                        id="metadata-extraction-error"
                        message={errors.extractionStatus?.message?.toString()}
                    />
                    {isPAR &&
                        fallback &&
                        String(fallback.id) === details.uploadedFileId && (
                            <div className="my-5 w-full max-w-md space-y-3 rounded-lg border bg-white p-4 text-left text-sm">
                                <h3 className="font-semibold">
                                    Continue with manual metadata
                                </h3>
                                <label className="block">
                                    Reason for continuing manually
                                    <textarea
                                        className="mt-1 block w-full rounded border p-2"
                                        value={manualReason}
                                        maxLength={1000}
                                        onChange={(event) =>
                                            setManualReason(event.target.value)
                                        }
                                    />
                                </label>
                                <label className="flex items-start gap-2">
                                    <input
                                        type="checkbox"
                                        checked={manualVerified}
                                        onChange={(event) =>
                                            setManualVerified(
                                                event.target.checked,
                                            )
                                        }
                                    />
                                    I verified the report details against the
                                    current PDF and will use it to enter any
                                    additional metadata.
                                </label>
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={
                                        !manualVerified ||
                                        !manualReason.trim() ||
                                        state.draftStatus === 'saving'
                                    }
                                    onClick={() => {
                                        void saveDraft({
                                            par_manual_metadata_reason:
                                                manualReason.trim(),
                                            par_manual_metadata_verified: true,
                                            expected_ai_file_id: fallback.id,
                                            expected_ai_file_checksum:
                                                fallback.checksum,
                                        }).catch(() =>
                                            setCheck((current) => current + 1),
                                        );
                                    }}
                                >
                                    Confirm manual continuation
                                </Button>
                            </div>
                        )}
                </div>
            ) : (
                <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_260px]">
                    <div className="space-y-4">
                        <div
                            data-validation-field="selectedPublicMetadata"
                            tabIndex={-1}
                            aria-invalid={
                                Boolean(errors.selectedPublicMetadata) ||
                                undefined
                            }
                            aria-describedby={
                                errors.selectedPublicMetadata
                                    ? 'public-metadata-error'
                                    : undefined
                            }
                            className="rounded-[10px] border border-[#e5e7eb] bg-[#f9fafb] p-3 text-xs text-[#4a5565]"
                        >
                            {manual
                                ? 'Public metadata selection is optional.'
                                : 'Select at least one public metadata field'}
                            {!manual && <RequiredIndicator />}
                            <InlineFieldError
                                id="public-metadata-error"
                                message={errors.selectedPublicMetadata?.message?.toString()}
                            />
                        </div>
                        <div className="rounded-[14px] border border-[#bbf7d0] bg-[#f0fdf4] p-4 text-sm text-[#008236]">
                            <div className="flex items-center gap-2 font-semibold">
                                <CheckCircle2 className="size-5" />
                                {manual
                                    ? 'Manual metadata continuation confirmed'
                                    : 'Metadata extraction completed'}
                            </div>
                            <p className="mt-1 text-xs text-[#008236]/75">
                                {data.analysisMessage ??
                                    'Review each section and choose what appears in the public repository preview.'}
                            </p>
                        </div>
                        {metadataKeys.map((key) => (
                            <MetadataSectionCard
                                key={key}
                                fieldKey={key}
                                metadata={data}
                                onValueChange={updateField}
                                onVisibilityToggle={togglePublic}
                                onCopySuggestion={
                                    isPAR ? copySuggestion : undefined
                                }
                                parIssues={props.parIssues}
                            />
                        ))}
                    </div>
                    <MetadataLivePreview metadata={data} />
                </div>
            )}
        </ReportStepLayout>
    );
}
