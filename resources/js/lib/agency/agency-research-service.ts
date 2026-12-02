import { fetchApi } from '@/lib/api-client';
import type {
    AccessType,
    AgencyUploadState,
    MetadataKey,
} from '@/types/agency-upload';
import type {
    RepositoryAccessType,
    RepositoryAuthor,
    RepositoryUpdatePayload,
} from '@/types/repository';
import type { ReportDocumentType } from '@/types/upload/reportWorkflow';

export type AgencyResearchRecord = {
    id: number;
    agency_id?: number | null;
    superseded_by_id?: number | null;
    title: string;
    abstract?: string | null;
    authors: string[] | string;
    publication_year?: number | null;
    category?: string | null;
    document_type?: 'research-study' | ReportDocumentType | null;
    sdgs?: string[];
    keywords?: string[];
    public_metadata?: PublicMetadataField[];
    public_metadata_fields?: PublicMetadataKey[];
    par_supplementary_metadata?: PARSupplementaryMetadata;
    status: string;
    capabilities?: { can_update?: boolean };
    access_level?: string | null;
    embargo_until?: string | null;
    external_url?: string | null;
    research_owner_name?: string | null;
    research_owner_email?: string | null;
    notify_owner_access_requests?: boolean;
    notify_owner_research_inquiries?: boolean;
    send_owner_copy_to_admin?: boolean;
    report_detail?: AgencyResearchReportDetail | null;
    performance_items?: AgencyResearchPerformanceItem[];
    report_highlights?: AgencyResearchHighlight[];
    par_monitoring?: AgencyResearchPARMonitoring;
    files?: AgencyResearchFile[];
    submitted_at?: string | null;
    created_at?: string | null;
    updated_at?: string | null;
    agency?: {
        name?: string | null;
        short_name?: string | null;
    };
};

export type AgencyResearchReportDetail = {
    id?: number;
    research_id?: number;
    reporting_period?: string | null;
    period_start_date?: string | null;
    period_end_date?: string | null;
    project_start_date?: string | null;
    project_end_date?: string | null;
    allotted_budget?: string | number | null;
    released_amount?: string | number | null;
    obligated_amount?: string | number | null;
    utilized_amount?: string | number | null;
    physical_accomplishment_percent?: string | number | null;
    financial_as_of_date?: string | null;
    period_allotted_budget?: string | number | null;
    period_released_amount?: string | number | null;
    period_obligated_amount?: string | number | null;
    period_utilized_amount?: string | number | null;
    pap_categories?: string[];
    pap_description?: string | null;
    beneficiary_sectors?: string[];
    performance_remarks?: string | null;
    last_wizard_step?: string | null;
    draft_version?: number;
};

export type AgencyResearchPerformanceItem = {
    id?: number;
    research_id?: number;
    project_name?: string | null;
    target_value?: string | number | null;
    actual_value?: string | number | null;
    target_numeric_value?: string | number | null;
    actual_numeric_value?: string | number | null;
    cumulative_target_value?: string | number | null;
    cumulative_actual_value?: string | number | null;
    physical_variance?: string | number | null;
    variance_explanation?: string | null;
    unit?: string | null;
    accomplishment_percentage?: string | number | null;
    project_status?: string | null;
    remarks?: string | null;
    sort_order?: number | null;
};

export type AgencyResearchPARMonitoring = {
    period_start_date?: string | null;
    period_end_date?: string | null;
    period_allotted_budget?: string | number | null;
    period_released_amount?: string | number | null;
    period_obligated_amount?: string | number | null;
    period_utilized_amount?: string | number | null;
    performance_items?: AgencyResearchPerformanceItem[];
    issues?: Array<{
        id?: number;
        description?: string | null;
        impact?: string | null;
        status?: string | null;
        sort_order?: number;
    }>;
    corrective_actions?: Array<{
        id?: number;
        par_issue_id?: number | null;
        description?: string | null;
        owner?: string | null;
        due_date?: string | null;
        status?: string | null;
        sort_order?: number;
    }>;
    next_period_activities?: Array<{
        id?: number;
        activity?: string | null;
        target_value?: string | number | null;
        target_unit?: string | null;
        due_date?: string | null;
        sort_order?: number;
    }>;
};

export type AgencyResearchFile = {
    id: number;
    research_id: number;
    agency_id?: number | null;
    report_highlight_id?: number | null;
    original_name: string;
    mime_type: string | null;
    size_bytes: number;
    checksum?: string | null;
    file_type: string;
    status: string;
    archived_at?: string | null;
    uploaded_at?: string | null;
    created_at?: string | null;
    metadata?: {
        par_replacement?: { previous_file_id: number };
        par_initial_upload?: { operation_id: string | null };
        par_manual_metadata_file_id?: number;
        par_manual_metadata_checksum?: string;
    };
};

export type PARMainPdfState = {
    draft_version: number;
    updated_at: string | null;
    can_replace: boolean;
    file: {
        id: number;
        name: string;
        size: number;
        type: string | null;
        operation_id: string | null;
    };
};

export async function getPARMainPdf(id: string) {
    const { data } = await fetchApi<PARMainPdfState>(
        `/api/agency/research/${id}/par-main-pdf`,
        { cache: 'no-store' },
    );

    return data;
}

export async function replacePARMainPdf(
    id: string,
    file: File,
    version: number,
    currentFile: number,
    operation: string,
) {
    const body = new FormData();
    body.append('file', file);
    body.append('expected_draft_version', String(version));
    body.append('expected_main_file_id', String(currentFile));
    body.append('operation_id', operation);
    const { data } = await fetchApi<PARMainPdfState>(
        `/api/agency/research/${id}/par-main-pdf`,
        { method: 'POST', body },
    );

    return data;
}

export type AgencyResearchHighlight = {
    id?: number;
    research_id?: number;
    title?: string | null;
    description?: string | null;
    is_featured?: boolean;
    sort_order?: number;
    files?: AgencyResearchFile[];
};

export type AgencyResearchPayload = {
    title: string;
    abstract?: string | null;
    authors?: string[];
    publication_year?: number | null;
    category?: string | null;
    sdg_tags?: string[];
    keywords?: string[];
    public_metadata?: PublicMetadataField[];
    public_metadata_fields?: PublicMetadataKey[];
    par_supplementary_metadata?: PARSupplementaryMetadata;
    access_level?: string;
    embargo_until?: string | null;
    external_url?: string | null;
    research_owner_name?: string;
    research_owner_email?: string;
    notify_owner_access_requests?: boolean;
    notify_owner_research_inquiries?: boolean;
    send_owner_copy_to_admin?: boolean;
    report_details?: AgencyResearchReportDetail;
    performance_items?: AgencyResearchPerformanceItem[];
    report_highlights?: AgencyResearchHighlight[];
    par_issues?: AgencyResearchPARMonitoring['issues'];
    par_corrective_actions?: AgencyResearchPARMonitoring['corrective_actions'];
    par_next_period_activities?: AgencyResearchPARMonitoring['next_period_activities'];
    expected_updated_at?: string | null;
    expected_draft_version?: number | null;
    expected_ai_file_id?: number;
    expected_ai_file_checksum?: string;
    par_manual_metadata_reason?: string;
    par_manual_metadata_verified?: boolean;
};

export type PublicMetadataKey =
    | MetadataKey
    | 'publication_year'
    | 'funding_source'
    | 'implementing_agency'
    | 'project_leader'
    | 'study_location'
    | 'sdg_tags';

export type PublicMetadataField = {
    key: PublicMetadataKey;
    label: string;
    value: string;
};

export type PARSupplementaryMetadata = Partial<
    Record<
        | 'methodology'
        | 'review_of_related_literature'
        | 'theoretical_framework'
        | 'results_and_discussion',
        string | null
    >
>;

export async function createAgencyResearchDraft(
    payload: AgencyResearchPayload,
) {
    const { data } = await fetchApi<AgencyResearchRecord>(
        '/api/agency/research',
        {
            method: 'POST',
            body: JSON.stringify(payload),
        },
    );

    return data;
}

export async function createAgencyReportDraft(
    documentType: ReportDocumentType,
    payload: AgencyResearchPayload,
) {
    const { data } = await fetchApi<AgencyResearchRecord>(
        `/api/agency/research/reports/${documentType}`,
        {
            method: 'POST',
            body: JSON.stringify(payload),
        },
    );

    return data;
}

export async function getAgencyResearch(id: string | number) {
    const { data } = await fetchApi<AgencyResearchRecord>(
        `/api/agency/research/${id}`,
    );

    return data;
}

export async function createPARWithRetryKey(
    payload: AgencyResearchPayload,
    key: string,
) {
    const { data, meta } = await fetchApi<
        AgencyResearchRecord,
        { idempotency_replayed?: boolean }
    >('/api/agency/research/reports/project-accomplishment', {
        method: 'POST',
        headers: { 'Idempotency-Key': key },
        body: JSON.stringify(payload),
    });

    return { record: data, replayed: meta?.idempotency_replayed === true };
}

export async function updateAgencyResearchDraft(
    id: string | number,
    payload: AgencyResearchPayload,
) {
    const { data } = await fetchApi<AgencyResearchRecord>(
        `/api/agency/research/${id}`,
        {
            method: 'PATCH',
            body: JSON.stringify(payload),
        },
    );

    return data;
}

export async function submitAgencyResearch(
    id: string | number,
    notes?: string,
    concurrency?: {
        expectedUpdatedAt?: string | null;
        expectedDraftVersion?: number | null;
    },
) {
    const { data } = await fetchApi<AgencyResearchRecord>(
        `/api/agency/research/${id}/submit`,
        {
            method: 'POST',
            body: JSON.stringify({
                notes,
                expected_updated_at: concurrency?.expectedUpdatedAt ?? null,
                expected_draft_version:
                    concurrency?.expectedDraftVersion ?? null,
            }),
        },
    );

    return data;
}

export async function saveAgencyResearchDraft(
    state: AgencyUploadState,
    id?: string | number | null,
) {
    const payload = mapUploadStateToResearchPayload(state);

    return id
        ? updateAgencyResearchDraft(id, payload)
        : createAgencyResearchDraft(payload);
}

export function mapUploadStateToResearchPayload(
    state: AgencyUploadState,
): AgencyResearchPayload {
    const metadata = Object.fromEntries(
        state.metadata.map((field) => [field.key, field.value.trim()]),
    ) as Record<string, string | undefined>;
    const title =
        metadata.title ||
        state.manualTitle.trim() ||
        state.file?.name.replace(/\.[^.]+$/u, '') ||
        'Untitled Research';
    const keywords =
        metadata.keywords
            ?.split(',')
            .map((keyword) => keyword.trim())
            .filter(Boolean) ?? [];
    const authors =
        metadata.authors
            ?.split(',')
            .map((author) => author.trim())
            .filter(Boolean) ?? [];

    return {
        title,
        abstract: metadata.abstract || null,
        authors,
        publication_year: new Date().getFullYear(),
        category: state.researchCategory || 'Uncategorized',
        sdg_tags: state.selectedSdgs.map((sdg) => `SDG ${sdg}`),
        keywords,
        public_metadata_fields: state.metadata
            .filter((field) => field.isPublic)
            .map((field) => field.key),
        public_metadata: state.metadata
            .filter((field) => field.isPublic)
            .map((field) => ({
                key: field.key,
                label: field.label,
                value: field.value.trim(),
            })),
        access_level: mapAccessTypeToApi(state.accessType),
        embargo_until:
            state.accessType === 'embargo' ? state.embargoDate : null,
        external_url:
            state.accessType === 'external-link'
                ? state.externalUrl.trim()
                : null,
        research_owner_name: state.researchOwnerName.trim(),
        research_owner_email: state.researchOwnerEmail.trim().toLowerCase(),
        notify_owner_access_requests: state.notifyAccessRequests,
        notify_owner_research_inquiries: state.notifyResearchInquiries,
        send_owner_copy_to_admin: state.sendCopyToAdmin,
    };
}

export function mapRepositoryPayloadToResearchPayload(
    payload: RepositoryUpdatePayload,
): AgencyResearchPayload {
    return {
        title: payload.title,
        abstract: payload.abstract,
        authors: payload.authors.map(formatRepositoryAuthor).filter(Boolean),
        publication_year: payload.year,
        category: payload.category,
        sdg_tags: payload.sdgs,
        keywords: payload.keywords,
        access_level: mapRepositoryAccessTypeToApi(payload.accessType),
        embargo_until:
            payload.accessType === 'embargo' ? payload.embargoUntil : null,
        external_url:
            payload.accessType === 'external-link'
                ? payload.externalLink
                : null,
    };
}

function formatRepositoryAuthor(author: RepositoryAuthor) {
    return author.email ? `${author.name} <${author.email}>` : author.name;
}

function mapAccessTypeToApi(accessType: AccessType) {
    if (accessType === 'request') {
        return 'request_required';
    }

    if (accessType === 'embargo') {
        return 'embargoed';
    }

    if (accessType === 'external-link') {
        return 'restricted';
    }

    return accessType;
}

function mapRepositoryAccessTypeToApi(accessType: RepositoryAccessType) {
    if (accessType === 'request-access') {
        return 'request_required';
    }

    if (accessType === 'embargo') {
        return 'embargoed';
    }

    if (accessType === 'external-link') {
        return 'restricted';
    }

    return accessType;
}
