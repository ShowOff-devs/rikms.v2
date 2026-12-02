import { parDraftConflict } from '@/features/reports/par/retry';
import { REPORT_STEP_IDS } from '@/lib/upload/report-workflow';
import type { UploadWizardStoreApi } from '@/stores/uploadWizardStore';
import type {
    ReportDetailsData,
    ReportHighlightsData,
    ReportHighlightSupportingFile,
} from '@/types/upload/reportWorkflow';

export async function applyPARSupportingFileWrite(
    store: UploadWizardStoreApi,
    expected: { researchId: string; draftVersion: number },
    write: () => Promise<
        {
            draftVersion: number | undefined;
            updatedAt: string | null | undefined;
        } & ({ added: ReportHighlightSupportingFile } | { removedId: string })
    >,
    ensureWizardPage: () => void,
) {
    const result = await write();
    ensureWizardPage();

    store.setState((state) => {
        const details = state.stepData[
            REPORT_STEP_IDS.details
        ] as ReportDetailsData;

        if (
            details.researchId !== expected.researchId ||
            details.serverDraftVersion !== expected.draftVersion ||
            result.draftVersion !== expected.draftVersion + 1
        ) {
            throw parDraftConflict();
        }

        const highlights = state.stepData[
            REPORT_STEP_IDS.highlights
        ] as ReportHighlightsData;
        const fileId = 'added' in result ? result.added.id : result.removedId;
        const supportingFiles = highlights.supportingFiles.filter(
            (file) => file.id !== fileId,
        );

        if ('added' in result) {
            supportingFiles.push(result.added);
        }

        return {
            stepData: {
                ...state.stepData,
                [REPORT_STEP_IDS.details]: {
                    ...details,
                    serverDraftVersion: result.draftVersion,
                    serverUpdatedAt:
                        result.updatedAt ?? details.serverUpdatedAt,
                } satisfies ReportDetailsData,
                [REPORT_STEP_IDS.highlights]: {
                    ...highlights,
                    supportingFiles,
                    uploadError: null,
                } satisfies ReportHighlightsData,
            },
        };
    });
}
