import { afterEach, expect, it, vi } from 'vitest';
import { exportSystemAnalyticsReport } from '@/lib/admin/system-analytics-service';

vi.mock('@/lib/download-file', () => ({
    downloadResponseFile: vi.fn(async () => ({ fileName: 'analytics.csv' })),
}));

afterEach(() => vi.unstubAllGlobals());

it.each([true, false])(
    'exports selected sections with includeCurrentFilters=%s',
    async (includeCurrentFilters) => {
        const fetchMock = vi.fn<(url: string) => Promise<Response>>(
            async () => new Response(),
        );
        vi.stubGlobal('fetch', fetchMock);

        await exportSystemAnalyticsReport(
            {
                format: 'csv',
                dateRange: 'custom',
                startDate: '2026-08-01',
                endDate: '2026-08-20',
                includeSummaryMetrics: true,
                includeUploadTrends: false,
                includeResearchByAgency: false,
                includeResearchByCategory: false,
                includeSDGContribution: false,
                includeMostAccessedResearch: false,
                includeAccessRequestStatus: false,
                includePlatformUsageActivity: true,
                includeCurrentFilters,
            },
            { researchCategory: 'Governance' },
        );

        const url = new URL(fetchMock.mock.calls[0][0], 'https://rikms.test');
        expect(url.pathname).toBe('/api/admin/analytics/export');
        expect(url.searchParams.getAll('sections[]')).toEqual([
            'metrics',
            'platformUsageActivity',
        ]);
        expect(url.searchParams.get('start_date')).toBe('2026-08-01');
        expect(url.searchParams.get('end_date')).toBe('2026-08-20');
        expect(url.searchParams.get('researchCategory')).toBe(
            includeCurrentFilters ? 'Governance' : null,
        );
    },
);
