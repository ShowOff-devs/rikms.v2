import {
    ApiError,
    apiMessage,
    fetchApi,
    rateLimitMessage,
    SESSION_EXPIRED_MESSAGE,
} from '@/lib/api-client';
import { downloadResponseFile } from '@/lib/download-file';
import type {
    AccessRequestBreakdown,
    AgencyAnalyticsPayload,
    AgencyAnalyticsSummary,
    AnalyticsExportResult,
    AnalyticsFilters,
    AnalyticsFilterOptions,
    MostAccessedResearch,
} from '@/types/analytics';

const allValue = 'all';

function paramsFromFilters(filters: AnalyticsFilters = {}) {
    const params = new URLSearchParams();

    Object.entries(filters).forEach(([key, value]) => {
        if (value && value !== allValue) {
            params.set(key, value);
        }
    });

    return params;
}

function analyticsUrl(filters: AnalyticsFilters = {}) {
    const params = paramsFromFilters(filters);
    const query = params.toString();

    return `/api/agency/analytics${query ? `?${query}` : ''}`;
}

export function filterAnalyticsRecords(
    records: AgencyAnalyticsPayload['records'],
    filters: AnalyticsFilters,
) {
    void filters;

    return records;
}

export function getAnalyticsFilterOptions(): AnalyticsFilterOptions {
    return {
        years: [],
        documentTypes: [],
        categories: [],
        sdgs: [],
        statuses: ['approved', 'pending', 'denied'],
        accessTypes: [],
    };
}

export async function fetchAnalyticsFilterOptions(signal?: AbortSignal) {
    const { data } = await fetchApi<AnalyticsFilterOptions>(
        '/api/agency/analytics/filter-options',
        { signal },
    );

    return data;
}

export async function getAgencyAnalytics(filters: AnalyticsFilters = {}) {
    const { data } = await fetchApi<AgencyAnalyticsPayload>(
        analyticsUrl(filters),
    );

    return data;
}

export async function getAgencyAnalyticsSummary(
    filters: AnalyticsFilters = {},
) {
    const params = paramsFromFilters(filters);
    params.set('view', 'summary');
    const { data } = await fetchApi<AgencyAnalyticsSummary>(
        `/api/agency/analytics?${params.toString()}`,
    );

    return data;
}

export function repositoryAnalyticsLoadError(error: unknown): string {
    const fallback = 'Unable to load repository analytics. Please try again.';

    if (!(error instanceof ApiError)) {
        return 'Could not reach the analytics service. Check your connection and try again.';
    }

    switch (error.status) {
        case 401:
        case 419:
            return SESSION_EXPIRED_MESSAGE;
        case 403:
            return 'Your account does not have access to repository analytics.';
        case 422:
        case 429:
            return apiMessage(error, fallback);
        default:
            return fallback;
    }
}

export async function getSummaryMetrics(filters: AnalyticsFilters = {}) {
    return (await getAgencyAnalytics(filters)).summaryMetrics;
}

export async function getYearlyPublications(filters: AnalyticsFilters = {}) {
    return (await getAgencyAnalytics(filters)).yearlyPublications;
}

export async function getCategoryDistribution(filters: AnalyticsFilters = {}) {
    return (await getAgencyAnalytics(filters)).categoryDistribution;
}

export async function getSDGContributions(filters: AnalyticsFilters = {}) {
    return (await getAgencyAnalytics(filters)).sdgContributions;
}

export async function getMostAccessedResearch(
    filters: AnalyticsFilters = {},
): Promise<MostAccessedResearch[]> {
    return (await getAgencyAnalytics(filters)).mostAccessedResearch;
}

export async function getAccessRequestBreakdown(
    filters: AnalyticsFilters = {},
): Promise<AccessRequestBreakdown> {
    return (await getAgencyAnalytics(filters)).accessRequestBreakdown;
}

export async function getDownloadTrends(filters: AnalyticsFilters = {}) {
    return (await getAgencyAnalytics(filters)).downloadTrends;
}

export async function exportAgencyAnalyticsReport(
    filters: AnalyticsFilters = {},
    format: 'pdf' | 'csv' = 'csv',
): Promise<AnalyticsExportResult> {
    const params = paramsFromFilters(filters);
    params.set('format', format);
    const query = params.toString();
    const url = `/api/agency/analytics/export${query ? `?${query}` : ''}`;
    const response = await fetch(url, {
        credentials: 'same-origin',
        headers: {
            Accept: format === 'pdf' ? 'application/pdf' : 'text/csv',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });

    if (!response.ok) {
        throw new Error(
            response.status === 429
                ? rateLimitMessage(response, 'Too many export requests.')
                : 'Unable to export agency analytics report.',
        );
    }

    const { fileName } = await downloadResponseFile(
        response,
        `agency-research-analytics-${filters.year ?? 'all-years'}.${format}`,
    );

    return {
        success: true,
        fileName,
        generatedAt: new Date().toISOString(),
        filters,
    };
}
