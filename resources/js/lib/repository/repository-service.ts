import {
    repositoryAccessTypeLabels,
    repositoryCategoryColors,
    repositoryDocumentTypeColors,
    repositoryDocumentTypeLabels,
    repositorySdgColors,
    repositoryStatusLabels,
} from '@/data/repository-display';
import { normalizeModerationIssueType } from '@/data/research-moderation-options';
import {
    mapRepositoryPayloadToResearchPayload,
    submitAgencyResearch,
    updateAgencyResearchDraft,
} from '@/lib/agency/agency-research-service';
import { fetchApi } from '@/lib/api-client';
import type {
    RepositoryAccessType,
    RepositoryAnalytics,
    RepositoryDistributionPoint,
    RepositoryDocumentType,
    RepositoryFacets,
    RepositoryFileReplacement,
    RepositoryItem,
    RepositoryQuery,
    RepositorySearchResult,
    RepositoryStatus,
    RepositoryUpdatePayload,
} from '@/types/repository';

type AgencyResearchApiRecord = {
    id: number;
    revision_parent_id?: number | null;
    superseded_by_id?: number | null;
    revision_number?: number | null;
    title: string;
    abstract?: string | null;
    authors: string[] | string;
    agency?: { short_name?: string | null; name?: string | null };
    publication_year?: number | null;
    document_type?: string | null;
    repository_type?: RepositoryDocumentType;
    status: string;
    revision_required?: boolean;
    moderation_issue_type?: string | null;
    moderation_note?: string | null;
    moderated_at?: string | null;
    moderation_reviewer_name?: string | null;
    capabilities?: {
        can_update?: boolean;
        can_submit?: boolean;
        can_archive?: boolean;
        can_create_revision?: boolean;
    };
    access_level?: string | null;
    sdgs?: string[];
    category?: string | null;
    keywords?: string[];
    downloads?: number;
    embargo_until?: string | null;
    external_url?: string | null;
    files?: AgencyResearchFileApiRecord[];
    created_at?: string | null;
    updated_at?: string | null;
};

type AgencyResearchFileApiRecord = {
    id: number;
    report_highlight_id?: number | null;
    original_name: string;
    mime_type?: string | null;
    extension?: string | null;
    size_bytes?: number | null;
    file_type?: string | null;
    status?: string | null;
    metadata?: Record<string, unknown> | null;
    uploaded_at?: string | null;
    created_at?: string | null;
};

const normalize = (value: string | number) => String(value).toLowerCase();

type RepositoryCounts = Record<
    | 'documentTypes'
    | 'years'
    | 'statuses'
    | 'sdgs'
    | 'accessTypes'
    | 'categories',
    Record<string, number>
>;

type RepositoryMeta = {
    pagination: {
        current_page: number;
        per_page: number;
        total: number;
        last_page: number;
    };
    facets: RepositoryCounts;
    analytics: { counts: RepositoryCounts; total: number; aiTagged: number };
};

function distribution(
    counts: Record<string, number>,
    colors: Record<string, string>,
): RepositoryDistributionPoint[] {
    return Object.entries(counts)
        .map(([label, value]) => ({
            label,
            value,
            color: colors[label] ?? '#1e3a8a',
        }))
        .sort(
            (first, second) =>
                second.value - first.value ||
                first.label.localeCompare(second.label),
        );
}

function formatBytes(bytes?: number | null) {
    if (!bytes || bytes <= 0) {
        return 'Pending metadata';
    }

    const units = ['B', 'KB', 'MB', 'GB'];
    let value = bytes;
    let unitIndex = 0;

    while (value >= 1024 && unitIndex < units.length - 1) {
        value /= 1024;
        unitIndex += 1;
    }

    return `${value.toFixed(unitIndex === 0 ? 0 : 1)} ${units[unitIndex]}`;
}

function firstNumber(...values: unknown[]) {
    for (const value of values) {
        if (typeof value === 'number' && Number.isFinite(value)) {
            return value;
        }

        if (typeof value === 'string' && value.trim()) {
            const parsed = Number.parseInt(value, 10);

            if (Number.isFinite(parsed)) {
                return parsed;
            }
        }
    }

    return 0;
}

function activeMainFiles(files?: AgencyResearchFileApiRecord[]) {
    return [...(files ?? [])]
        .filter(
            (file) =>
                file.status !== 'deleted' &&
                file.status !== 'archived' &&
                !file.report_highlight_id,
        )
        .sort((first, second) => {
            const uploadedAtDifference =
                new Date(
                    second.uploaded_at ?? second.created_at ?? 0,
                ).getTime() -
                new Date(first.uploaded_at ?? first.created_at ?? 0).getTime();

            return uploadedAtDifference || second.id - first.id;
        });
}

function latestActiveFile(files?: AgencyResearchFileApiRecord[]) {
    return activeMainFiles(files)[0];
}

export function resolveRepositoryDocumentType({
    documentType,
    fileType,
    category,
}: {
    documentType?: string | null;
    fileType?: string | null;
    category?: string | null;
}): RepositoryDocumentType {
    const type = normalize(documentType ?? fileType ?? category ?? '');

    if (type.includes('terminal')) {
        return 'terminal-report';
    }

    if (type.includes('project') || type.includes('accomplishment')) {
        return 'project-accomplishment';
    }

    return 'research-study';
}

function mapRepositoryDocumentType(
    record: AgencyResearchApiRecord,
    file?: AgencyResearchFileApiRecord,
): RepositoryDocumentType {
    return resolveRepositoryDocumentType({
        documentType: record.document_type,
        fileType: file?.file_type,
        category: record.category,
    });
}

function mapRepositoryDocumentTypeToFileType(
    documentType?: RepositoryDocumentType,
) {
    if (documentType === 'terminal-report') {
        return 'terminal-report';
    }

    if (documentType === 'project-accomplishment') {
        return 'project-accomplishment';
    }

    return 'research_document';
}

function mapRepositoryFileInfo(
    record: AgencyResearchApiRecord,
    file?: AgencyResearchFileApiRecord,
) {
    if (!file) {
        return {
            name: 'No file uploaded',
            size: 'Pending metadata',
            uploadedAt: record.created_at ?? new Date().toISOString(),
            type: 'PDF',
            pages: 0,
            canDownload: false,
        };
    }

    return {
        id: String(file.id),
        name: file.original_name,
        size: formatBytes(file.size_bytes),
        uploadedAt:
            file.uploaded_at ??
            file.created_at ??
            record.created_at ??
            new Date().toISOString(),
        type:
            file.mime_type ??
            (file.extension ? file.extension.toUpperCase() : 'PDF'),
        pages: firstNumber(file.metadata?.page_count, file.metadata?.pages),
        canDownload: file.status !== 'deleted',
        status: file.status ?? 'active',
    };
}

function calculateMetadataCompletion(
    record: AgencyResearchApiRecord,
    file?: AgencyResearchFileApiRecord,
) {
    const checks = [
        record.title,
        record.abstract,
        Array.isArray(record.authors)
            ? record.authors.length > 0
            : record.authors,
        record.publication_year,
        record.category,
        record.sdgs && record.sdgs.length > 0,
        record.keywords && record.keywords.length > 0,
        record.access_level,
        file?.original_name,
        file?.size_bytes,
    ];

    const completed = checks.filter(Boolean).length;

    return Math.round((completed / checks.length) * 100);
}

export function getRepositoryFacets(
    counts?: RepositoryCounts,
): RepositoryFacets {
    const options = <T extends string>(
        labels: Record<T, string>,
        values?: Record<string, number>,
    ) =>
        (Object.keys(labels) as T[]).map((value) => ({
            value,
            label: labels[value],
            count: values?.[value] ?? 0,
        }));

    return {
        documentTypes: options(
            repositoryDocumentTypeLabels,
            counts?.documentTypes,
        ),
        statuses: options(repositoryStatusLabels, counts?.statuses),
        accessTypes: options(repositoryAccessTypeLabels, counts?.accessTypes),
        years: Object.entries(counts?.years ?? {})
            .map(([label, count]) => ({ value: Number(label), label, count }))
            .sort((first, second) => second.value - first.value),
        sdgs: Array.from({ length: 17 }, (_, index) => {
            const sdg = `SDG ${index + 1}`;

            return { value: sdg, label: sdg, count: counts?.sdgs[sdg] ?? 0 };
        }),
        categories: Object.entries(counts?.categories ?? {})
            .map(([label, count]) => ({ value: label, label, count }))
            .sort((first, second) => first.label.localeCompare(second.label)),
    };
}

function getRepositoryAnalytics({
    counts,
    total,
    aiTagged,
}: RepositoryMeta['analytics']): RepositoryAnalytics {
    const sdgDistribution = distribution(counts.sdgs, repositorySdgColors);

    return {
        totalDocuments: total,
        publishedDocuments: counts.statuses.published ?? 0,
        sdgCount: sdgDistribution.length,
        aiTaggedCount: aiTagged,
        sdgDistribution,
        documentTypeDistribution: distribution(
            counts.documentTypes,
            repositoryDocumentTypeColors,
        ).map((point) => ({
            ...point,
            label: repositoryDocumentTypeLabels[
                point.label as RepositoryDocumentType
            ],
        })),
        topSdgs: sdgDistribution.slice(0, 8),
        categoryBreakdown: distribution(
            counts.categories,
            repositoryCategoryColors,
        ),
    };
}

export async function searchRepository(
    query: RepositoryQuery,
    signal?: AbortSignal,
): Promise<RepositorySearchResult> {
    const params = new URLSearchParams({
        page: String(query.page),
        per_page: String(query.perPage),
        sort: query.sort,
    });
    const filters = {
        document_type: query.documentType,
        year: query.year,
        status: query.status,
        sdg: query.sdg,
        access_type: query.accessType,
        category: query.category,
    };

    if (query.search.trim()) {
        params.set('search', query.search.trim());
    }

    for (const [key, value] of Object.entries(filters)) {
        if (value !== 'all') {
            params.set(key, String(value));
        }
    }

    const { data, meta } = await fetchApi<
        AgencyResearchApiRecord[],
        RepositoryMeta
    >(`/api/agency/research/repository?${params}`, { signal });

    return {
        items: data.map(mapRepositoryItemFromApi),
        total: meta.pagination.total,
        page: meta.pagination.current_page,
        perPage: meta.pagination.per_page,
        totalPages: meta.pagination.last_page,
        facets: getRepositoryFacets(meta.facets),
        analytics: getRepositoryAnalytics(meta.analytics),
    };
}

export async function getRepositoryItemById(
    id: string,
): Promise<RepositoryItem | null> {
    const { data } = await fetchApi<AgencyResearchApiRecord>(
        `/api/agency/research/${id}`,
    );

    return mapRepositoryItemFromApi(data);
}

export async function updateRepositoryItem(
    id: string,
    payload: RepositoryUpdatePayload,
): Promise<RepositoryItem | null> {
    const updatedItem = await updateAgencyResearchDraft(
        id,
        mapRepositoryPayloadToResearchPayload(payload),
    );

    return mapRepositoryItemFromApi(updatedItem);
}

export async function saveRepositoryItemAsDraft(
    id: string,
    payload: RepositoryUpdatePayload,
) {
    return updateRepositoryItem(id, payload);
}

export async function publishRepositoryItem(
    id: string,
    payload: RepositoryUpdatePayload,
) {
    await updateRepositoryItem(id, payload);

    return mapRepositoryItemFromApi(await submitAgencyResearch(id));
}

export async function createRepositoryRevision(
    id: string,
): Promise<RepositoryItem | null> {
    const { data } = await fetchApi<AgencyResearchApiRecord>(
        `/api/agency/research/${id}/revision`,
        {
            method: 'POST',
        },
    );

    return mapRepositoryItemFromApi(data);
}

export async function archiveRepositoryItem(
    id: string,
): Promise<RepositoryItem | null> {
    const { data } = await fetchApi<AgencyResearchApiRecord>(
        `/api/agency/research/${id}/archive`,
        {
            method: 'POST',
            body: JSON.stringify({
                reason: 'Archived from agency repository editor.',
            }),
        },
    );

    return mapRepositoryItemFromApi(data);
}

export async function restoreRepositoryItem(
    id: string,
): Promise<RepositoryItem | null> {
    const { data } = await fetchApi<AgencyResearchApiRecord>(
        `/api/agency/research/${id}/restore`,
        {
            method: 'POST',
        },
    );

    return mapRepositoryItemFromApi(data);
}

export async function replaceRepositoryFile(
    id: string,
    file: RepositoryFileReplacement,
): Promise<RepositoryItem | null> {
    await uploadRepositoryFile(id, file);

    return getRepositoryItemById(id);
}

async function uploadRepositoryFile(
    id: string,
    file: RepositoryFileReplacement,
) {
    if (!file.file) {
        throw new Error(
            'A selected file is required for repository file upload.',
        );
    }

    const formData = new FormData();
    formData.append('file', file.file);
    formData.append(
        'file_type',
        mapRepositoryDocumentTypeToFileType(file.documentType),
    );
    formData.append('visibility', 'private');
    formData.append('access_level', 'restricted');

    await fetchApi(`/api/agency/research/${id}/files`, {
        method: 'POST',
        body: formData,
    });
}

export async function addRepositoryFiles(
    id: string,
    files: File[],
    documentType?: RepositoryDocumentType,
): Promise<RepositoryItem | null> {
    if (files.length === 0) {
        throw new Error('Select at least one PDF document to upload.');
    }

    for (const file of files) {
        await uploadRepositoryFile(id, {
            name: file.name,
            size: formatBytes(file.size),
            type: file.type || 'application/pdf',
            file,
            documentType,
        });
    }

    return getRepositoryItemById(id);
}

export async function downloadRepositoryFile(
    researchId: string,
    fileId: string,
    fileName: string,
) {
    const response = await fetch(
        `/api/agency/research/${encodeURIComponent(researchId)}/files/${encodeURIComponent(fileId)}/download`,
        {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/octet-stream',
                'X-Requested-With': 'XMLHttpRequest',
            },
        },
    );

    if (!response.ok) {
        throw new Error('Unable to download the selected research file.');
    }

    const blob = await response.blob();
    const url = window.URL.createObjectURL(blob);
    const link = document.createElement('a');

    link.href = url;
    link.download = fileName;
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.URL.revokeObjectURL(url);
}

export async function previewRepositoryFile(
    researchId: string,
    fileId: string,
) {
    const response = await fetch(
        `/api/agency/research/${encodeURIComponent(researchId)}/files/${encodeURIComponent(fileId)}/download`,
        {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/pdf',
                'X-Requested-With': 'XMLHttpRequest',
            },
        },
    );

    if (!response.ok) {
        throw new Error('Unable to preview the selected research file.');
    }

    const blob = await response.blob();
    const url = window.URL.createObjectURL(blob);
    const link = document.createElement('a');

    link.href = url;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    link.click();
    window.setTimeout(() => window.URL.revokeObjectURL(url), 60_000);
}

function mapRepositoryItemFromApi(
    record: AgencyResearchApiRecord,
): RepositoryItem {
    const authors = Array.isArray(record.authors)
        ? record.authors
        : record.authors
              .split(',')
              .map((author) => author.trim())
              .filter(Boolean);
    const file = latestActiveFile(record.files);
    const fileInfo = mapRepositoryFileInfo(record, file);
    const files = activeMainFiles(record.files).map((item) =>
        mapRepositoryFileInfo(record, item),
    );

    return {
        id: String(record.id),
        revisionParentId: record.revision_parent_id
            ? String(record.revision_parent_id)
            : undefined,
        supersededById: record.superseded_by_id
            ? String(record.superseded_by_id)
            : undefined,
        revisionNumber: record.revision_number ?? 1,
        title: record.title,
        abstract: record.abstract ?? '',
        authors: authors.map((name) => ({ name, email: '' })),
        agency: record.agency?.short_name ?? record.agency?.name ?? '',
        documentType:
            record.repository_type ?? mapRepositoryDocumentType(record, file),
        year: record.publication_year ?? null,
        status: mapRepositoryStatus(record.status),
        capabilities: {
            canUpdate: Boolean(record.capabilities?.can_update),
            canSubmit: Boolean(record.capabilities?.can_submit),
            canArchive: Boolean(record.capabilities?.can_archive),
            canCreateRevision: Boolean(
                record.capabilities?.can_create_revision,
            ),
        },
        moderationNote: record.moderation_note?.trim() || undefined,
        moderationConcernType: record.moderation_issue_type
            ? normalizeModerationIssueType(record.moderation_issue_type)
            : undefined,
        moderationRequestedAt: record.moderated_at ?? undefined,
        moderationReviewerName: record.moderation_reviewer_name ?? undefined,
        accessType: mapRepositoryAccessType(
            record.access_level,
            record.external_url,
        ),
        sdgs: record.sdgs ?? [],
        category: record.category ?? 'Uncategorized',
        keywords: record.keywords ?? [],
        metadataCompletion: calculateMetadataCompletion(record, file),
        digitalLibraryScore: Math.min(
            100,
            (file ? 70 : 45) + Math.min(record.downloads ?? 0, 30),
        ),
        isAiTagged:
            Boolean(file?.metadata?.ai_processing) ||
            Boolean(file?.metadata?.ai_metadata_status),
        publisher: record.agency?.name ?? '',
        externalLink: record.external_url ?? undefined,
        embargoUntil: record.embargo_until ?? undefined,
        file: fileInfo,
        files,
        versions: [
            {
                id: `${record.id}-current`,
                label:
                    (record.revision_number ?? 1) > 1
                        ? `Revision ${record.revision_number}`
                        : 'Original version',
                actor: 'RIKMS',
                timestamp: record.updated_at ?? new Date().toISOString(),
            },
        ],
        createdAt: record.created_at ?? new Date().toISOString(),
        updatedAt: record.updated_at ?? new Date().toISOString(),
    };
}

function mapRepositoryStatus(status: string): RepositoryStatus {
    if (status === 'rejected') {
        return 'revision-required';
    }

    if (
        status === 'draft' ||
        status === 'approved' ||
        status === 'published' ||
        status === 'archived' ||
        status === 'superseded'
    ) {
        return status;
    }

    if (status === 'submitted' || status === 'under_review') {
        return 'pending';
    }

    return 'unknown';
}

function mapRepositoryAccessType(
    accessLevel?: string | null,
    externalUrl?: string | null,
): RepositoryAccessType {
    if (externalUrl) {
        return 'external-link';
    }

    if (accessLevel === 'public' || accessLevel === 'restricted') {
        return accessLevel;
    }

    if (accessLevel === 'embargo' || accessLevel === 'embargoed') {
        return 'embargo';
    }

    if (accessLevel === 'request_required') {
        return 'request-access';
    }

    return 'request-access';
}
