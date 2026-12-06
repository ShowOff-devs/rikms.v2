import { FileText, Zap } from 'lucide-react';
import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import ReportStepLayout from '@/components/upload/reports/ReportStepLayout';
import ConfirmationModal from '@/components/upload/shared/ConfirmationModal';
import FileUploader from '@/components/upload/shared/FileUploader';
import {
    InlineFieldError,
    RequiredIndicator,
} from '@/components/upload/shared/ReportFieldFeedback';
import { PARValidationField } from '@/features/reports/par/ValidationFeedback';
import { requireReportWorkflow } from '@/features/reports/workflow-definition';
import { apiMessage } from '@/lib/api-client';
import { REPORT_STEP_IDS } from '@/lib/upload/report-workflow';
import { uploadReportFile } from '@/lib/upload/services/report-upload-service';
import {
    uploadLimitBytes,
    uploadLimitLabel,
    useEffectiveUploadLimitMb,
} from '@/lib/upload/upload-limits';
import { cn } from '@/lib/utils';
import type { ReportDetailsData } from '@/types/upload/reportWorkflow';
import type { UploadWizardStepProps } from '@/types/uploadWizard';

function getFileError(file: File, uploadLimitMb: number) {
    const extension = file.name.split('.').pop()?.toLowerCase();

    if (!extension || extension !== 'pdf') {
        return 'Upload a PDF report document.';
    }

    if (file.size > uploadLimitBytes(uploadLimitMb)) {
        return `Maximum file size is ${uploadLimitLabel(uploadLimitMb)}.`;
    }

    return null;
}

export default function ReportDetailsStep(
    props: UploadWizardStepProps & { additionalContent?: ReactNode },
) {
    const { config, state, stepData, setStepData, errors, additionalContent } =
        props;
    const data = stepData as ReportDetailsData;
    const [replacement, setReplacement] = useState<File | null>(null);
    const [replacing, setReplacing] = useState(false);
    const replacementInFlight = useRef(false);
    const attachedPAR = Boolean(
        props.replacePARPdf && data.researchId && data.uploadedFileId,
    );
    const workflowDefinition = requireReportWorkflow(config.reportWorkflow);
    const uploadLimitMb = useEffectiveUploadLimitMb();
    const uploadLimitText = uploadLimitLabel(uploadLimitMb);
    const fileError =
        data.uploadStatus === 'error'
            ? (data.uploadError ??
              `Upload a PDF file up to ${uploadLimitText}.`)
            : props.uploadPARPdf && data.uploadStatus === 'uploaded'
              ? (data.uploadError ??
                (props.parIssues
                    ? errors.uploadedFile?.message?.toString()
                    : undefined))
              : errors.uploadedFile?.message?.toString();
    const projectStartDateError = errors.projectStartDate?.message?.toString();
    const projectEndDateError = errors.projectEndDate?.message?.toString();
    const reportingPeriodError = errors.reportingPeriod?.message?.toString();
    const reportingYearError = errors.reportingYear?.message?.toString();
    const agencyError = errors.agency?.message?.toString();
    const agencyValid = data.agency.trim().length > 0 && !agencyError;

    const updateDetails = (updates: Partial<ReportDetailsData>) => {
        setStepData({
            ...data,
            ...updates,
        } satisfies ReportDetailsData);
    };

    const handleFile = async (file: File) => {
        const error = getFileError(file, uploadLimitMb);

        if (error) {
            if (props.uploadPARPdf && data.uploadedFileId) {
                updateDetails({ uploadError: error });

                return;
            }

            updateDetails({
                uploadedFile: null,
                uploadedFileName: file.name,
                uploadedFileType: file.type,
                uploadedFileSize: file.size,
                uploadStatus: 'error',
                uploadError: error,
            });

            return;
        }

        if (props.uploadPARPdf) {
            if (attachedPAR) {
                if (data.parMainPdfCanReplace) {
                    setReplacement(file);
                }

                return;
            }

            await props.uploadPARPdf(file).catch(() => undefined);

            return;
        }

        const nextDetails: ReportDetailsData = {
            ...data,
            uploadedFile: file,
            uploadedFileName: file.name,
            uploadedFileType: file.type,
            uploadedFileSize: file.size,
            uploadStatus: 'uploading',
            uploadError: null,
            browserRecoveryRestored: false,
        };

        updateDetails(nextDetails);

        try {
            const draft = await workflowDefinition.saveDraft(
                workflowDefinition.buildData({
                    ...state.stepData,
                    [REPORT_STEP_IDS.details]: nextDetails,
                }),
            );
            const uploadedFile = await uploadReportFile(
                draft.id,
                file,
                workflowDefinition.documentType,
            );

            setStepData({
                ...nextDetails,
                researchId: String(draft.id),
                serverUpdatedAt: draft.updated_at ?? null,
                serverDraftVersion: draft.report_detail?.draft_version ?? null,
                uploadedFileId: uploadedFile.id,
                uploadedFileName: uploadedFile.name,
                uploadedFileType: uploadedFile.type,
                uploadedFileSize: uploadedFile.size,
                uploadStatus: 'uploaded',
                uploadError: null,
                browserRecoveryRestored: false,
            } satisfies ReportDetailsData);
        } catch (error) {
            setStepData({
                ...nextDetails,
                uploadedFile: null,
                uploadStatus: 'error',
                uploadError: apiMessage(
                    error,
                    'The upload failed. Try selecting the file again.',
                ),
            } satisfies ReportDetailsData);
        }
    };

    const confirmReplacement = async () => {
        if (
            !replacement ||
            !props.replacePARPdf ||
            replacementInFlight.current
        ) {
            return;
        }

        replacementInFlight.current = true;
        setReplacing(true);

        try {
            await props.replacePARPdf(replacement);
        } catch {
            // The wizard preserves and reports the authoritative attachment.
        } finally {
            replacementInFlight.current = false;
            setReplacing(false);
            setReplacement(null);
        }
    };

    return (
        <ReportStepLayout
            {...props}
            icon={<FileText className="size-5" />}
            title="Document Details"
            description="Upload your document file and provide basic information. AI will extract detailed metadata in the next step."
        >
            <div className="space-y-5">
                <div>
                    <p className="mb-2 text-sm font-semibold text-[#344054]">
                        Report PDF <RequiredIndicator />
                    </p>
                    {data.browserRecoveryRestored && !data.uploadedFileName ? (
                        <div
                            role="note"
                            className="mb-3 rounded-[10px] border border-[#fde68a] bg-[#fffbeb] p-3 text-xs leading-5 text-[#92400e]"
                        >
                            Browser recovery restores form fields only. For
                            security, PDF files are never stored in browser
                            recovery. Select the report PDF again before
                            continuing.
                        </div>
                    ) : null}
                    <FileUploader
                        accept=".pdf,application/pdf"
                        fileName={data.uploadedFileName}
                        helperText={
                            data.uploadStatus === 'uploading'
                                ? (data.uploadError ?? 'Uploading to RIKMS...')
                                : `PDF - Max ${uploadLimitText}`
                        }
                        error={replacing ? undefined : fileError}
                        validationField="uploadedFile"
                        errorId="uploaded-file-error"
                        disabled={
                            replacing ||
                            (Boolean(props.uploadPARPdf) &&
                                data.uploadStatus === 'uploading')
                        }
                        buttonLabel={attachedPAR ? 'Replace PDF' : undefined}
                        showPicker={
                            !attachedPAR || data.parMainPdfCanReplace === true
                        }
                        onFileSelect={handleFile}
                    />
                    {attachedPAR && (
                        <div className="mt-2 flex flex-wrap items-center gap-3 text-xs text-[#475467]">
                            <span>
                                Current PDF
                                {data.uploadedFileSize != null
                                    ? ` · ${(data.uploadedFileSize / 1024).toFixed(1)} KB`
                                    : ''}
                            </span>
                            <a
                                className="font-semibold underline"
                                href={`/api/agency/research/${data.researchId}/files/${data.uploadedFileId}/download`}
                            >
                                View current PDF
                            </a>
                        </div>
                    )}
                    <ConfirmationModal
                        open={replacement !== null}
                        title="Replace the main PDF?"
                        description="The current PDF stays attached until the replacement passes validation and scanning. AI suggestions from the previous PDF will need to be refreshed."
                        confirmLabel="Confirm replacement"
                        pendingLabel="Replacing PDF..."
                        isSubmitting={replacing}
                        onOpenChange={(open) => {
                            if (!open && !replacementInFlight.current) {
                                setReplacement(null);
                            }
                        }}
                        onConfirm={() => void confirmReplacement()}
                    >
                        <p className="text-sm break-all">{replacement?.name}</p>
                        {replacing && (
                            <p role="status" className="text-sm">
                                {data.uploadError ??
                                    'Validating, scanning, and saving the replacement.'}
                            </p>
                        )}
                    </ConfirmationModal>
                </div>

                {additionalContent}

                <label className="block">
                    <span className="text-sm font-semibold text-[#344054]">
                        Report Title
                    </span>
                    <PARValidationField
                        issues={props.parIssues}
                        path="reportTitle"
                    >
                        <input
                            value={data.reportTitle}
                            onChange={(event) =>
                                updateDetails({
                                    reportTitle: event.target.value,
                                })
                            }
                            className="mt-2 h-11 w-full rounded-[10px] border border-[#d1d5dc] px-3 text-sm outline-none focus:border-[#1e3a8a] focus:ring-2 focus:ring-[#1e3a8a]/10"
                            placeholder="Manual title override (optional)..."
                        />
                    </PARValidationField>
                    <span className="mt-1 block text-xs text-[#99a1af]">
                        Optional - AI will auto-detect from document content
                    </span>
                </label>

                <label className="block">
                    <span className="text-sm font-semibold text-[#344054]">
                        Description
                    </span>
                    <PARValidationField
                        issues={props.parIssues}
                        path="reportDescription"
                    >
                        <textarea
                            value={data.reportDescription}
                            onChange={(event) =>
                                updateDetails({
                                    reportDescription: event.target.value,
                                })
                            }
                            rows={3}
                            className="mt-2 w-full rounded-[10px] border border-[#d1d5dc] px-3 py-2 text-sm outline-none focus:border-[#1e3a8a] focus:ring-2 focus:ring-[#1e3a8a]/10"
                            placeholder="Brief description of this submission..."
                        />
                    </PARValidationField>
                </label>

                <div className="grid gap-4 md:grid-cols-2">
                    <label className="block">
                        <span className="text-sm font-semibold text-[#344054]">
                            Project Start Date
                            <RequiredIndicator />
                        </span>
                        <input
                            id="project-start-date"
                            data-validation-field="projectStartDate"
                            type="date"
                            value={data.projectStartDate}
                            onChange={(event) =>
                                updateDetails({
                                    projectStartDate: event.target.value,
                                })
                            }
                            aria-invalid={Boolean(projectStartDateError)}
                            aria-describedby={
                                projectStartDateError
                                    ? 'project-start-date-error'
                                    : undefined
                            }
                            className={cn(
                                'mt-2 h-11 w-full rounded-[10px] border px-3 text-sm outline-none focus:border-[#1e3a8a] focus:ring-2 focus:ring-[#1e3a8a]/10',
                                projectStartDateError
                                    ? 'border-[#fb2c36]'
                                    : 'border-[#d1d5dc]',
                            )}
                        />
                        <InlineFieldError
                            id="project-start-date-error"
                            message={projectStartDateError}
                        />
                    </label>

                    <label className="block">
                        <span className="text-sm font-semibold text-[#344054]">
                            Project End Date
                            <RequiredIndicator />
                        </span>
                        <input
                            type="date"
                            id="project-end-date"
                            data-validation-field="projectEndDate"
                            value={data.projectEndDate}
                            onChange={(event) =>
                                updateDetails({
                                    projectEndDate: event.target.value,
                                })
                            }
                            aria-invalid={Boolean(projectEndDateError)}
                            aria-describedby={
                                projectEndDateError
                                    ? 'project-end-date-error'
                                    : undefined
                            }
                            className={cn(
                                'mt-2 h-11 w-full rounded-[10px] border px-3 text-sm outline-none focus:border-[#1e3a8a] focus:ring-2 focus:ring-[#1e3a8a]/10',
                                projectEndDateError
                                    ? 'border-[#fb2c36]'
                                    : 'border-[#d1d5dc]',
                            )}
                        />
                        <InlineFieldError
                            id="project-end-date-error"
                            message={projectEndDateError}
                        />
                    </label>
                </div>

                <div className="grid gap-4 md:grid-cols-2">
                    <label className="block">
                        <span className="text-sm font-semibold text-[#344054]">
                            Reporting Period
                            <RequiredIndicator />
                        </span>
                        <select
                            value={data.reportingPeriod}
                            data-validation-field="reportingPeriod"
                            onChange={(event) =>
                                updateDetails({
                                    reportingPeriod: event.target.value,
                                })
                            }
                            aria-invalid={Boolean(reportingPeriodError)}
                            aria-describedby={
                                reportingPeriodError
                                    ? 'reporting-period-error'
                                    : undefined
                            }
                            className={cn(
                                'mt-2 h-11 w-full rounded-[10px] border px-3 text-sm outline-none focus:border-[#1e3a8a] focus:ring-2 focus:ring-[#1e3a8a]/10',
                                reportingPeriodError
                                    ? 'border-[#fb2c36]'
                                    : 'border-[#d1d5dc]',
                            )}
                        >
                            <option value="">Select period</option>
                            {workflowDefinition.reportingPeriods.map(
                                (period) => (
                                    <option key={period} value={period}>
                                        {period}
                                    </option>
                                ),
                            )}
                        </select>
                        <InlineFieldError
                            id="reporting-period-error"
                            message={reportingPeriodError}
                        />
                    </label>

                    <label className="block">
                        <span className="text-sm font-semibold text-[#344054]">
                            Reporting Year
                            <RequiredIndicator />
                        </span>
                        <input
                            type="number"
                            min={1900}
                            max={new Date().getFullYear() + 1}
                            data-validation-field="reportingYear"
                            value={data.reportingYear}
                            onChange={(event) =>
                                updateDetails({
                                    reportingYear: event.target.value,
                                })
                            }
                            aria-invalid={Boolean(reportingYearError)}
                            aria-describedby={
                                reportingYearError
                                    ? 'reporting-year-error'
                                    : undefined
                            }
                            className={cn(
                                'mt-2 h-11 w-full rounded-[10px] border px-3 text-sm outline-none focus:border-[#1e3a8a] focus:ring-2 focus:ring-[#1e3a8a]/10',
                                reportingYearError
                                    ? 'border-[#fb2c36]'
                                    : 'border-[#d1d5dc]',
                            )}
                            inputMode="numeric"
                        />
                        <InlineFieldError
                            id="reporting-year-error"
                            message={reportingYearError}
                        />
                    </label>
                </div>

                <label className="block">
                    <span className="text-sm font-semibold text-[#344054]">
                        Agency
                        <RequiredIndicator />
                    </span>
                    <div
                        role="textbox"
                        aria-readonly="true"
                        aria-invalid={!agencyValid}
                        aria-describedby={
                            agencyError ? 'agency-error' : undefined
                        }
                        data-validation-field="agency"
                        tabIndex={-1}
                        className={cn(
                            'mt-2 flex h-11 items-center justify-between rounded-[10px] border bg-[#eff6ff] px-3 text-sm font-semibold text-[#1e3a8a] outline-none focus:ring-2 focus:ring-[#1e3a8a]/20',
                            agencyValid
                                ? 'border-[#bfdbfe]'
                                : 'border-[#fb2c36]',
                        )}
                    >
                        <span className="inline-flex items-center gap-2">
                            <Zap className="size-4" />
                            {data.agency || 'Agency unavailable'}
                        </span>
                        {agencyValid ? (
                            <span className="rounded-full bg-[#dbeafe] px-2 py-0.5 text-[10px]">
                                Auto-filled
                            </span>
                        ) : null}
                    </div>
                    <InlineFieldError id="agency-error" message={agencyError} />
                </label>
            </div>
        </ReportStepLayout>
    );
}
