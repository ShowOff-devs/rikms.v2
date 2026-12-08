import { fetchApi } from '@/lib/api-client';
import { downloadResponseFile } from '@/lib/download-file';
import type {
    AccessRequestStatusSummary,
    AnalyticsExportOptions,
    AnalyticsExportResult,
    MostAccessedResearch,
    PlatformUsageActivity,
    ResearchByAgency,
    ResearchByCategory,
    ResearchUploadTrend,
    SDGContribution,
    SystemAnalyticsFilterOptions,
    SystemAnalyticsFilters,
    SystemAnalyticsMetric,
    SystemAnalyticsPayload,
} from '@/types/system-analytics';

function params(filters: SystemAnalyticsFilters = {}) {
    const searchParams = new URLSearchParams();

    Object.entries(filters).forEach(([key, value]) => {
        if (value && value !== 'all') {
            searchParams.set(key, value);
        }
    });

    return searchParams.toString();
}

export async function getSystemAnalyticsMetrics(
    filters: SystemAnalyticsFilters = {},
): Promise<SystemAnalyticsMetric[]> {
    const analytics = await getSystemAnalytics(filters);

    return analytics.metrics;
}

export async function getResearchUploadTrends(
    filters: SystemAnalyticsFilters = {},
): Promise<ResearchUploadTrend[]> {
    const analytics = await getSystemAnalytics(filters);

    return analytics.uploadTrends;
}

export async function getResearchByAgency(
    filters: SystemAnalyticsFilters = {},
): Promise<ResearchByAgency[]> {
    const analytics = await getSystemAnalytics(filters);

    return analytics.researchByAgency;
}

export async function getResearchByCategory(
    filters: SystemAnalyticsFilters = {},
): Promise<ResearchByCategory[]> {
    const analytics = await getSystemAnalytics(filters);

    return analytics.researchByCategory;
}

export async function getSDGContribution(
    filters: SystemAnalyticsFilters = {},
): Promise<SDGContribution[]> {
    const analytics = await getSystemAnalytics(filters);

    return analytics.sdgContribution;
}

export async function getMostAccessedResearch(
    filters: SystemAnalyticsFilters = {},
): Promise<MostAccessedResearch[]> {
    const analytics = await getSystemAnalytics(filters);

    return analytics.mostAccessedResearch;
}

export async function getAccessRequestStatusSummary(
    filters: SystemAnalyticsFilters = {},
): Promise<AccessRequestStatusSummary> {
    const analytics = await getSystemAnalytics(filters);

    return analytics.accessRequestStatus;
}

export async function getPlatformUsageActivity(
    filters: SystemAnalyticsFilters = {},
): Promise<PlatformUsageActivity[]> {
    const analytics = await getSystemAnalytics(filters);

    return analytics.platformUsageActivity;
}

export async function getSystemAnalytics(
    filters: SystemAnalyticsFilters = {},
    dateRange?: string,
): Promise<SystemAnalyticsPayload> {
    const searchParams = new URLSearchParams(params(filters));

    if (dateRange && dateRange !== 'all-time') {
        searchParams.set('date_range', dateRange);
    }

    const query = searchParams.toString();
    const response = await fetchApi<SystemAnalyticsPayload>(
        `/api/admin/analytics/overview${query ? `?${query}` : ''}`,
    );

    return response.data;
}

export async function getSystemAnalyticsFilterOptions(): Promise<SystemAnalyticsFilterOptions> {
    const analytics = await getSystemAnalytics();

    return analytics.filterOptions;
}

export async function exportSystemAnalyticsReport(
    options: AnalyticsExportOptions,
    filters: SystemAnalyticsFilters = {},
): Promise<AnalyticsExportResult> {
    const exportParams = new URLSearchParams(
        params(options.includeCurrentFilters ? filters : {}),
    );
    const sections = {
        metrics: options.includeSummaryMetrics,
        uploadTrends: options.includeUploadTrends,
        researchByAgency: options.includeResearchByAgency,
        researchByCategory: options.includeResearchByCategory,
        sdgContribution: options.includeSDGContribution,
        mostAccessedResearch: options.includeMostAccessedResearch,
        accessRequestStatus: options.includeAccessRequestStatus,
        platformUsageActivity: options.includePlatformUsageActivity,
    };

    for (const [section, included] of Object.entries(sections)) {
        if (included) {
            exportParams.append('sections[]', section);
        }
    }

    exportParams.set('format', options.format);
    exportParams.set('date_range', options.dateRange);

    if (options.startDate) {
        exportParams.set('start_date', options.startDate);
    }

    if (options.endDate) {
        exportParams.set('end_date', options.endDate);
    }

    const response = await fetch(
        `/api/admin/analytics/export?${exportParams.toString()}`,
        {
            credentials: 'same-origin',
            headers: {
                Accept:
                    options.format === 'pdf' ? 'application/pdf' : 'text/csv',
                'X-Requested-With': 'XMLHttpRequest',
            },
        },
    );

    if (!response.ok) {
        throw new Error('Unable to export analytics report.');
    }

    const generatedAt = new Date().toISOString();
    const { fileName } = await downloadResponseFile(
        response,
        `rikms-system-analytics-${generatedAt.slice(0, 10)}.${options.format}`,
    );

    return {
        id: `system-analytics-export-${Date.now()}`,
        fileName,
        format: options.format,
        generatedAt,
        status: 'ready',
    };
}
