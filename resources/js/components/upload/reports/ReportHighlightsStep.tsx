import { Star, Trash2, Upload } from 'lucide-react';
import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import ReportStepLayout from '@/components/upload/reports/ReportStepLayout';
import CharacterCounter from '@/components/upload/shared/CharacterCounter';
import FileUploader from '@/components/upload/shared/FileUploader';
import {
    InlineFieldError,
    RequiredIndicator,
} from '@/components/upload/shared/ReportFieldFeedback';
import { requireReportWorkflow } from '@/features/reports/workflow-definition';
import { apiMessage } from '@/lib/api-client';
import { buildUploadDraftPath } from '@/lib/upload/draft-route';
import { REPORT_STEP_IDS } from '@/lib/upload/report-workflow';
import {
    removeReportFile,
    reportHighlightFileError,
    uploadReportHighlightFile,
} from '@/lib/upload/services/report-upload-service';
import { useEffectiveUploadLimitMb } from '@/lib/upload/upload-limits';
import { cn } from '@/lib/utils';
import type {
    ReportDetailsData,
    ReportHighlightsData,
} from '@/types/upload/reportWorkflow';
import type { UploadWizardStepProps } from '@/types/uploadWizard';

export default function ReportHighlightsStep(
    props: UploadWizardStepProps & { additionalContent?: ReactNode },
) {
    const {
        config,
        state,
        stepData,
        setStepData,
        setWorkflowStepData,
        writePARSupportingFile,
        errors,
        additionalContent,
    } = props;
    const data = stepData as ReportHighlightsData;
    const workflowDefinition = requireReportWorkflow(config.reportWorkflow);
    const [uploading, setUploading] = useState(false);
    const attachmentPending = useRef(false);
    const supportingFileMaxMb = Math.min(useEffectiveUploadLimitMb(20), 20);

    const updateHighlights = (updates: Partial<ReportHighlightsData>) => {
        setStepData({
            ...data,
            ...updates,
        } satisfies ReportHighlightsData);
    };

    const writePARFile = async (
        change: Parameters<NonNullable<typeof writePARSupportingFile>>[0],
    ) => {
        if (!writePARSupportingFile || attachmentPending.current) {
            return;
        }

        attachmentPending.current = true;
        setUploading(true);

        try {
            await writePARSupportingFile(change);
        } finally {
            attachmentPending.current = false;
            setUploading(false);
        }
    };

    const addSupportingFile = async (file: File) => {
        if (attachmentPending.current) {
            return;
        }

        const fileError = reportHighlightFileError(
            file,
            data.supportingFiles.length,
            supportingFileMaxMb * 1024 * 1024,
        );

        if (fileError) {
            updateHighlights({ uploadError: fileError });

            return;
        }

        if (
            !data.highlightTitle.trim() ||
            data.highlightDescription.trim().length < 40
        ) {
            updateHighlights({
                uploadError:
                    'Enter the highlight title and a 40-character description before adding files.',
            });

            return;
        }

        if (writePARSupportingFile) {
            await writePARFile({ file });

            return;
        }

        setUploading(true);
        updateHighlights({ uploadError: null });

        try {
            const workflow = workflowDefinition.buildData({
                ...state.stepData,
                [REPORT_STEP_IDS.highlights]: data,
            });
            workflow.details.lastWizardStep = REPORT_STEP_IDS.highlights;
            const draft = await workflowDefinition.saveDraft(workflow);
            const highlight = draft.report_highlights?.[0];

            if (!highlight?.id) {
                throw new Error('Save the highlight before uploading files.');
            }

            const details = state.stepData[
                REPORT_STEP_IDS.details
            ] as ReportDetailsData;

            const checkpoint = {
                ...details,
                researchId: String(draft.id),
                serverUpdatedAt: draft.updated_at ?? null,
                serverDraftVersion: draft.report_detail?.draft_version ?? null,
            } satisfies ReportDetailsData;

            const attachment = await uploadReportHighlightFile(
                draft.id,
                highlight.id,
                file,
            );
            setWorkflowStepData(REPORT_STEP_IDS.details, {
                ...checkpoint,
                serverUpdatedAt:
                    attachment.draftUpdatedAt ?? checkpoint.serverUpdatedAt,
                serverDraftVersion:
                    attachment.draftVersion ?? checkpoint.serverDraftVersion,
            });
            setStepData({
                ...data,
                highlightId: String(highlight.id),
                supportingFiles: [...data.supportingFiles, attachment],
                uploadError: null,
            } satisfies ReportHighlightsData);
            const draftPath = buildUploadDraftPath(config, draft.id);

            if (draftPath) {
                window.history.replaceState(
                    window.history.state,
                    '',
                    draftPath,
                );
            }
        } catch (error) {
            updateHighlights({
                uploadError: apiMessage(
                    error,
                    'Unable to upload the supporting file.',
                ),
            });
        } finally {
            setUploading(false);
        }
    };

    const removeSupportingFile = async (fileId: string) => {
        if (writePARSupportingFile) {
            await writePARFile({ removeId: fileId });

            return;
        }

        const details = state.stepData[
            REPORT_STEP_IDS.details
        ] as ReportDetailsData;

        if (!details.researchId) {
            return;
        }

        setUploading(true);

        try {
            const checkpoint = await removeReportFile(
                details.researchId,
                fileId,
            );

            if (checkpoint) {
                setWorkflowStepData(REPORT_STEP_IDS.details, {
                    ...details,
                    serverUpdatedAt: checkpoint.draft_updated_at,
                    serverDraftVersion: checkpoint.draft_version,
                } satisfies ReportDetailsData);
            }

            updateHighlights({
                supportingFiles: data.supportingFiles.filter(
                    (file) => file.id !== fileId,
                ),
                uploadError: null,
            });
        } catch (error) {
            updateHighlights({
                uploadError: apiMessage(
                    error,
                    'Unable to remove the supporting file.',
                ),
            });
        } finally {
            setUploading(false);
        }
    };

    return (
        <ReportStepLayout
            {...props}
            icon={<Star className="size-5" />}
            title="Highlights / Initiatives"
            description="Capture key accomplishments, success stories, major initiatives, and notable outcomes."
            tone="green"
        >
            <div className="space-y-5">
                {additionalContent}
                <label className="block">
                    <span className="text-sm font-semibold text-[#344054]">
                        Highlight Title
                        <RequiredIndicator />
                    </span>
                    <input
                        value={data.highlightTitle}
                        data-validation-field="highlightTitle"
                        onChange={(event) =>
                            updateHighlights({
                                highlightTitle: event.target.value,
                            })
                        }
                        className="mt-2 h-11 w-full rounded-[10px] border border-[#d1d5dc] px-3 text-sm outline-none focus:border-[#1e3a8a] focus:ring-2 focus:ring-[#1e3a8a]/10"
                    />
                    <InlineFieldError
                        id="highlight-title-error"
                        message={errors.highlightTitle?.message?.toString()}
                    />
                </label>

                <label className="block">
                    <span className="text-sm font-semibold text-[#344054]">
                        Description
                        <RequiredIndicator />
                    </span>
                    <textarea
                        value={data.highlightDescription}
                        data-validation-field="highlightDescription"
                        onChange={(event) =>
                            updateHighlights({
                                highlightDescription: event.target.value,
                            })
                        }
                        rows={6}
                        className="mt-2 w-full rounded-[10px] border border-[#d1d5dc] px-3 py-2 text-sm outline-none focus:border-[#1e3a8a] focus:ring-2 focus:ring-[#1e3a8a]/10"
                    />
                    <InlineFieldError
                        id="highlight-description-error"
                        message={errors.highlightDescription?.message?.toString()}
                    />
                    <div className="mt-1">
                        <CharacterCounter
                            value={data.highlightDescription}
                            min={40}
                        />
                    </div>
                </label>

                <FileUploader
                    accept=".png,.jpg,.jpeg,.pdf,image/png,image/jpeg,application/pdf"
                    helperText={`PNG - JPG - PDF - Max ${supportingFileMaxMb} MB`}
                    fileName={
                        data.supportingFiles.length > 0
                            ? `${data.supportingFiles.length} supporting file(s) selected`
                            : undefined
                    }
                    onFileSelect={addSupportingFile}
                    disabled={Boolean(writePARSupportingFile) && uploading}
                />
                <p className="-mt-3 text-xs text-[#6a7282]">
                    Up to 5 files, maximum {supportingFileMaxMb} MB each. Every
                    file is signature-validated, quarantined, and
                    malware-scanned before storage.
                </p>
                {data.uploadError ? (
                    <p
                        role="alert"
                        className="text-xs font-medium text-[#b91c1c]"
                    >
                        {data.uploadError}
                    </p>
                ) : null}
                {uploading ? (
                    <p className="text-xs font-medium text-[#1e3a8a]">
                        Processing supporting file…
                    </p>
                ) : null}

                <button
                    type="button"
                    onClick={() =>
                        updateHighlights({
                            featuredHighlight: !data.featuredHighlight,
                        })
                    }
                    className={cn(
                        'flex w-full items-center justify-between rounded-[14px] border p-4 text-left',
                        data.featuredHighlight
                            ? 'border-[#00a63e] bg-[#f0fdf4]'
                            : 'border-[#e5e7eb] bg-white',
                    )}
                >
                    <span>
                        <span className="block text-sm font-bold text-[#101828]">
                            Mark as Featured
                        </span>
                        <span className="mt-1 block text-xs text-[#6a7282]">
                            Featured highlights receive priority placement in
                            dashboards and public summaries.
                        </span>
                    </span>
                    <span
                        className={cn(
                            'flex h-6 w-11 items-center rounded-full p-1 transition-colors',
                            data.featuredHighlight
                                ? 'bg-[#00a63e]'
                                : 'bg-[#d1d5dc]',
                        )}
                    >
                        <span
                            className={cn(
                                'size-4 rounded-full bg-white transition-transform',
                                data.featuredHighlight && 'translate-x-5',
                            )}
                        />
                    </span>
                </button>

                {data.supportingFiles.length > 0 ? (
                    <div className="rounded-[14px] border border-[#e5e7eb] p-4">
                        <p className="mb-2 flex items-center gap-2 text-sm font-bold text-[#101828]">
                            <Upload className="size-4" />
                            Supporting files
                        </p>
                        <div className="space-y-1">
                            {data.supportingFiles.map((file) => (
                                <div
                                    key={file.id}
                                    className="flex items-center justify-between gap-3 text-xs text-[#6a7282]"
                                >
                                    <span>{file.name}</span>
                                    <button
                                        type="button"
                                        disabled={uploading}
                                        onClick={() =>
                                            void removeSupportingFile(file.id)
                                        }
                                        aria-label={`Remove ${file.name}`}
                                        className="rounded p-1 text-[#b91c1c] hover:bg-[#fff1f2]"
                                    >
                                        <Trash2 className="size-4" />
                                    </button>
                                </div>
                            ))}
                        </div>
                    </div>
                ) : null}
            </div>
        </ReportStepLayout>
    );
}
