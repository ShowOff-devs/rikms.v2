import { afterEach, expect, it, vi } from 'vitest';
import {
    exportSecurityReport,
    getSecurityAlerts,
    getSecurityEvents,
} from '@/lib/admin/security-center-service';
import { downloadResponseFile } from '@/lib/download-file';
import type { SecurityReportExportOptions } from '@/types/security-center';

vi.mock('@/lib/download-file', () => ({
    downloadResponseFile: vi.fn(async () => ({ fileName: 'security.csv' })),
}));

afterEach(() => {
    vi.unstubAllGlobals();
    vi.clearAllMocks();
});

it('loads only the requested page of resolved alerts', async () => {
    const fetchMock = vi.fn<(url: string) => Promise<Response>>(async () =>
        Response.json({
            data: [
                {
                    id: 12,
                    event_type: 'login.failed',
                    severity: 'high',
                    resolved_at: '2026-12-07',
                },
            ],
            meta: { pagination: { total: 21, last_page: 4 } },
        }),
    );
    vi.stubGlobal('fetch', fetchMock);

    const page = await getSecurityAlerts(
        { page: 2, perPage: 6, search: 'login failed' },
        'resolved',
    );

    expect(fetchMock).toHaveBeenCalledTimes(1);
    const params = new URL(fetchMock.mock.calls[0][0], 'https://example.test')
        .searchParams;
    expect(Object.fromEntries(params)).toMatchObject({
        page: '2',
        per_page: '6',
        search: 'login failed',
        resolved: 'true',
    });
    expect(page).toMatchObject({
        rows: [{ status: 'resolved' }],
        total: 21,
        lastPage: 4,
    });
});

it('uses a neutral type for non-login events', async () => {
    vi.stubGlobal(
        'fetch',
        vi.fn(async () =>
            Response.json({
                data: [
                    'login.success',
                    'login_failed',
                    'captcha.verification_failed',
                    'upload.security_rejected',
                    'logout',
                ].map((event_type, id) => ({
                    id,
                    event_type,
                    severity: 'low',
                })),
                meta: { pagination: { total: 5, last_page: 1 } },
            }),
        ),
    );

    const page = await getSecurityEvents({ page: 1, perPage: 8, search: '' });
    expect(page.rows.map((event) => event.type)).toEqual([
        'login-success',
        'login-failed',
        'other',
        'other',
        'other',
    ]);
});

const exportOptions: SecurityReportExportOptions = {
    format: 'csv',
    dateRange: 'last-7-days',
    includeSummary: false,
    includeAlerts: true,
    includeLoginActivity: false,
    includeActiveSessions: false,
    includeSecurityEvents: false,
    includeFailedLogins: false,
    includePermissionChanges: false,
};

it('downloads PDF exports using the PDF response type and extension', async () => {
    const pdf = new Response('%PDF-1.7', {
        headers: { 'Content-Type': 'application/pdf' },
    });
    const fetchMock = vi.fn<(url: string) => Promise<Response>>(
        async () => pdf,
    );
    vi.stubGlobal('fetch', fetchMock);

    await exportSecurityReport({ ...exportOptions, format: 'pdf' });

    expect(fetchMock.mock.calls[0][0]).toContain('format=pdf');
    expect(downloadResponseFile).toHaveBeenCalledWith(
        pdf,
        expect.stringMatching(/\.pdf$/),
    );
});

it('sends only opted-in CSV sections using accepted boolean values', async () => {
    const fetchMock = vi.fn<(url: string) => Promise<Response>>(
        async () =>
            new Response('csv', {
                headers: { 'Content-Type': 'text/csv; charset=UTF-8' },
            }),
    );
    vi.stubGlobal('fetch', fetchMock);

    await exportSecurityReport(exportOptions);

    const params = new URL(fetchMock.mock.calls[0][0], 'https://example.test')
        .searchParams;
    expect(Object.fromEntries(params)).toEqual({
        format: 'csv',
        date_range: 'last-7-days',
        include_alerts: '1',
    });
    expect(downloadResponseFile).toHaveBeenCalledOnce();
});

it('does not download successful HTML responses as CSV', async () => {
    vi.stubGlobal(
        'fetch',
        vi.fn(
            async () =>
                new Response('<html>Sign in</html>', {
                    headers: { 'Content-Type': 'text/html' },
                }),
        ),
    );

    await expect(exportSecurityReport(exportOptions)).rejects.toThrow(
        'unexpected response',
    );
    expect(downloadResponseFile).not.toHaveBeenCalled();
});
