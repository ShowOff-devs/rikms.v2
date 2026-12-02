import {
    createAgencyReportDraft,
    submitAgencyResearch,
    updateAgencyResearchDraft,
} from '@/lib/agency/agency-research-service';
import type {
    AgencyResearchPayload,
    AgencyResearchRecord,
} from '@/lib/agency/agency-research-service';
import type { ReportPersistenceOverrides } from '@/lib/upload/services/report-upload-service';
import type { ReportDocumentType } from '@/types/upload/reportWorkflow';

export async function persistReportDraft(
    documentType: ReportDocumentType,
    researchId: string | undefined,
    payload: AgencyResearchPayload,
    overrides: ReportPersistenceOverrides = {},
): Promise<AgencyResearchRecord> {
    const request = { ...payload, ...overrides };

    return researchId
        ? updateAgencyResearchDraft(researchId, request)
        : createAgencyReportDraft(documentType, request);
}

export async function persistReportSubmission(
    documentType: ReportDocumentType,
    researchId: string | undefined,
    payload: AgencyResearchPayload,
    overrides: ReportPersistenceOverrides = {},
): Promise<AgencyResearchRecord> {
    const draft = await persistReportDraft(
        documentType,
        researchId,
        payload,
        overrides,
    );

    return submitAgencyResearch(draft.id, undefined, {
        expectedUpdatedAt: draft.updated_at ?? null,
        expectedDraftVersion: draft.report_detail?.draft_version ?? null,
    });
}
