import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    clearSystemNotifications,
    exportActivityLogs,
    getActivityLogs,
    getSystemNotifications,
} from '@/lib/admin/system-activity-service';
import { downloadResponseFile } from '@/lib/download-file';
import type { ActivityExportOptions } from '@/types/system-activity';

vi.mock('@/lib/download-file', () => ({ downloadResponseFile: vi.fn() }));

function mockResponse(response: Response) {
    const fetchMock = vi.fn().mockResolvedValue(response);
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

function requestParams(fetchMock: ReturnType<typeof mockResponse>) {
    const [path] = fetchMock.mock.calls[0];

    return Object.fromEntries(
        new URL(path, 'https://example.test').searchParams,
    );
}

const exportOptions: ActivityExportOptions = {
    format: 'csv',
    dateRange: 'custom',
    startDate: '2026-11-01',
    endDate: '2026-11-30',
    includeNotifications: false,
    includeActivityLogs: true,
    includeTimeline: true,
    includeSecurityEvents: false,
};

afterEach(() => {
    vi.unstubAllGlobals();
    vi.resetAllMocks();
});

describe('system activity requests', () => {
    it('fetches only the requested notification page and preserves inbox counts', async () => {
        const fetchMock = mockResponse(
            Response.json({
                data: [],
                meta: {
                    pagination: { total: 31, last_page: 3 },
                    notification_counts: { read: 19, unread: 27 },
                },
            }),
        );

        await expect(
            getSystemNotifications('research-updates', 2, 15),
        ).resolves.toMatchObject({
            total: 31,
            totalPages: 3,
            counts: { read: 19, unread: 27 },
        });
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(requestParams(fetchMock)).toEqual({
            category: 'research-updates',
            page: '2',
            per_page: '15',
            include_counts: 'true',
        });
    });

    it('sends filters with the requested activity-log page', async () => {
        const fetchMock = mockResponse(
            Response.json({
                data: [],
                meta: { filter_options: { agencies: ['R&D'] } },
            }),
        );
        const filters = {
            query: 'budget review',
            agency: 'R&D',
            status: 'failed',
            role: 'Agency Admin',
            action: 'research.import.failed',
        } as const;

        const result = await getActivityLogs(filters, 2, 8);
        expect(requestParams(fetchMock)).toEqual({
            ...filters,
            page: '2',
            per_page: '8',
        });
        expect(result.filterOptions.agencies).toEqual(['R&D']);
    });

    it.each([
        ['all', undefined],
        ['read', undefined],
        ['current-category', 'security-alerts'],
    ] as const)(
        'sends the %s notification clear scope',
        async (scope, category) => {
            const fetchMock = mockResponse(
                Response.json({
                    data: {
                        updated_count: 2,
                        cleared_at: '2026-12-07T00:00:00Z',
                    },
                }),
            );
            await clearSystemNotifications(scope, category);

            expect(fetchMock).toHaveBeenCalledWith(
                '/api/admin/system-activity/notifications/clear',
                expect.objectContaining({
                    method: 'POST',
                    body: JSON.stringify({ scope, category }),
                }),
            );
        },
    );

    it('sends custom dates and selected sections to the CSV export', async () => {
        const csv = new Response('id,event', {
            headers: { 'Content-Type': 'text/csv; charset=UTF-8' },
        });
        const fetchMock = mockResponse(csv);
        vi.mocked(downloadResponseFile).mockResolvedValue({
            fileName: 'activity.csv',
        });

        await expect(exportActivityLogs(exportOptions)).resolves.toMatchObject({
            fileName: 'activity.csv',
            format: 'csv',
        });
        expect(requestParams(fetchMock)).toEqual({
            format: 'csv',
            date_range: 'custom',
            start_date: '2026-11-01',
            end_date: '2026-11-30',
            include_activity_logs: 'true',
            include_timeline: 'true',
            include_notifications: 'false',
            include_security_events: 'false',
        });
        expect(downloadResponseFile).toHaveBeenCalledWith(
            csv,
            expect.any(String),
        );
    });

    it.each([200, 422])(
        'does not download a non-CSV response with status %i',
        async (status) => {
            mockResponse(
                new Response('<html>Sign in</html>', {
                    status,
                    headers: { 'Content-Type': 'text/html' },
                }),
            );

            await expect(exportActivityLogs(exportOptions)).rejects.toThrow(
                'Unable to export activity logs.',
            );
            expect(downloadResponseFile).not.toHaveBeenCalled();
        },
    );
});
