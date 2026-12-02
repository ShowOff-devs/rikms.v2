import { parDraftConflict, uncertainWrite } from '@/features/reports/par/retry';
import type { PARMainPdfState } from '@/lib/agency/agency-research-service';
import type { ReportAIMetadataData } from '@/types/upload/reportWorkflow';

export function markPARMetadataStale(
    data: ReportAIMetadataData,
): ReportAIMetadataData {
    return {
        ...data,
        aiAnalysisStarted: false,
        aiAnalysisCompleted: false,
        extractionStatus: 'idle',
        aiGeneratedFields: [],
        analysisSourceFileId: undefined,
        manualMetadataFileId: undefined,
        analysisSourceChecksum: undefined,
        suggestions: undefined,
        suggestedFields: undefined,
        aiAcceptedFields: undefined,
        metadataValidated: false,
        analysisMessage:
            'This PDF was replaced. Run AI extraction on the current PDF before using suggestions.',
    };
}

export async function confirmPARReplacement(
    expected: { fileId: number; version: number },
    operation: string,
    read: () => Promise<PARMainPdfState>,
    replace: () => Promise<PARMainPdfState>,
    checking: () => void,
) {
    const matches = (state: PARMainPdfState) =>
        state.file.operation_id === operation &&
        state.file.id !== expected.fileId &&
        state.draft_version === expected.version + 1;

    try {
        const result = await replace();

        if (!matches(result)) {
            throw new Error(
                'The response did not confirm the PDF replacement.',
            );
        }

        return result;
    } catch (error) {
        if (!uncertainWrite(error)) {
            throw error;
        }

        checking();
        const current = await read();

        if (matches(current)) {
            return current;
        }

        if (
            current.file.id !== expected.fileId ||
            current.draft_version !== expected.version
        ) {
            throw parDraftConflict();
        }

        throw error;
    }
}
