import { fetchApi } from '@/lib/api-client';
import type {
    ArchiveActivity,
    ArchiveFilters,
    ArchivedResearch,
} from '@/types/archive';

type ResearchApiRecord = {
    id: number;
    agency?: { short_name?: string | null; name?: string | null } | null;
    title: string;
    authors?: string[];
    publication_year?: number | null;
    category?: string | null;
    document_type?: ArchivedResearch['documentType'] | null;
    access_level?: string | null;
    status: string;
    archived_at?: string | null;
    archived_by_user?: { name?: string | null; email?: string | null } | null;
    archive_capabilities?: {
        can_restore?: boolean;
        can_delete?: boolean;
    };
};

export type ArchivePageMeta = {
    pagination: {
        current_page: number;
        per_page: number;
        total: number;
        last_page: number;
        from: number | null;
        to: number | null;
    };
};

export type ArchiveResearchMeta = ArchivePageMeta & {
    years: number[];
    summary: {
        total_archived: number;
        recently_archived: number;
        restored: number;
    };
};

export async function getArchivedResearch(
    filters: ArchiveFilters,
    page: number,
    perPage: number,
    signal?: AbortSignal,
) {
    const query = new URLSearchParams({
        page: String(page),
        per_page: String(perPage),
    });

    if (filters.search.trim()) {
        query.set('keyword', filters.search.trim());
    }

    if (filters.documentType !== 'all') {
        query.set('document_type', filters.documentType);
    }

    if (filters.date.startsWith('year-')) {
        query.set('year', filters.date.slice(5));
    } else if (filters.date !== 'all') {
        query.set('recent_days', filters.date === 'last-7-days' ? '7' : '30');
    }

    const { data, meta } = await fetchApi<
        ResearchApiRecord[],
        ArchiveResearchMeta
    >(`/api/agency/archive/research?${query}`, { signal });

    return { records: data.map(mapApiArchivedResearch), meta };
}

export async function restoreArchivedResearch(
    id: string,
): Promise<ArchivedResearch | null> {
    const researchId = apiResearchId(id);

    if (researchId) {
        const { data } = await fetchApi<ResearchApiRecord>(
            `/api/agency/research/${researchId}/restore`,
            {
                method: 'POST',
            },
        );

        return mapApiArchivedResearch({
            ...data,
            status: 'archived',
            archived_at: data.archived_at ?? new Date().toISOString(),
        });
    }

    throw new Error(
        'Archived research restore requires a persisted API record.',
    );
}

export async function deleteArchivedResearch(
    id: string,
): Promise<ArchivedResearch | null> {
    const researchId = apiResearchId(id);

    if (researchId) {
        const { data } = await fetchApi<ResearchApiRecord>(
            `/api/agency/research/${researchId}/archive`,
            {
                method: 'DELETE',
            },
        );

        return mapApiArchivedResearch({
            ...data,
            status: 'archived',
            archived_at: data.archived_at ?? new Date().toISOString(),
        });
    }

    throw new Error(
        'Archived research delete requires a persisted API record.',
    );
}

const activityLabels = {
    'agency.research.archived': {
        type: 'research-archived',
        title: 'Research archived',
    },
    'agency.research.restored': {
        type: 'research-restored',
        title: 'Research restored',
    },
    'agency.research.deleted': {
        type: 'research-deleted',
        title: 'Research removed from archive',
    },
} as const;

type ArchiveActivityRecord = {
    id: number;
    event: keyof typeof activityLabels;
    title: string;
    actor_name: string | null;
    occurred_at: string | null;
};

export async function getArchiveActivity(page: number, signal?: AbortSignal) {
    const { data, meta } = await fetchApi<
        ArchiveActivityRecord[],
        ArchivePageMeta
    >(`/api/agency/archive/activity?page=${page}&per_page=6`, { signal });
    const activities: ArchiveActivity[] = data.map((event) => {
        const occurredAt = event.occurred_at
            ? new Date(event.occurred_at)
            : null;

        return {
            ...activityLabels[event.event],
            id: String(event.id),
            description: event.title,
            date: occurredAt?.toLocaleDateString() ?? 'Date unavailable',
            time:
                occurredAt?.toLocaleTimeString([], {
                    hour: 'numeric',
                    minute: '2-digit',
                }) ?? '',
            performedBy: event.actor_name ?? 'Actor unavailable',
        };
    });

    return { activities, pagination: meta.pagination };
}

function apiResearchId(id: string) {
    const numericId = Number(id.replace(/^research-/, ''));

    return Number.isSafeInteger(numericId) && numericId > 0 ? numericId : null;
}

function mapApiArchivedResearch(record: ResearchApiRecord): ArchivedResearch {
    return {
        id: `research-${record.id}`,
        title: record.title,
        authors: record.authors?.length ? record.authors : ['Unspecified'],
        year: record.publication_year ?? new Date().getFullYear(),
        archiveDate: record.archived_at ?? new Date().toISOString(),
        archivedBy: record.archived_by_user?.name ?? 'Actor unavailable',
        status: 'archived',
        originalStatus:
            record.access_level === 'restricted' ? 'restricted' : 'published',
        documentType: record.document_type ?? 'unclassified',
        agency:
            record.agency?.short_name ??
            record.agency?.name ??
            'Agency Repository',
        repositoryItemId: String(record.id),
        canRestore: record.archive_capabilities?.can_restore === true,
        canDelete: record.archive_capabilities?.can_delete === true,
    };
}
