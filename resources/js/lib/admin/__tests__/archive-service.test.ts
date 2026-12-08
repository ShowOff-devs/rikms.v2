import { afterEach, expect, it, vi } from 'vitest';
import { exportArchiveReport } from '@/lib/admin/archive-service';
import { downloadResponseFile } from '@/lib/download-file';

vi.mock('@/lib/download-file', () => ({
    downloadResponseFile: vi.fn(),
}));

afterEach(() => {
    vi.clearAllMocks();
    vi.unstubAllGlobals();
});

it('sends archive export date presets and custom bounds to the API', async () => {
    const response = new Response('Type,Title');
    const fetchMock = vi.fn().mockResolvedValue(response);
    vi.stubGlobal('fetch', fetchMock);
    vi.mocked(downloadResponseFile).mockResolvedValue({
        fileName: 'archive.csv',
    });
    const sections = {
        includeResearch: true,
        includeFiles: true,
        includeAgencies: true,
        includeUsers: true,
        includeRestoreActivity: false,
        includeDeletionActivity: false,
        includePendingDeletion: false,
    };

    await exportArchiveReport({
        ...sections,
        format: 'pdf',
        dateRange: 'custom',
        startDate: '2027-02-14',
        endDate: '2027-02-15',
    });
    await exportArchiveReport({
        ...sections,
        format: 'csv',
        dateRange: 'last-7-days',
    });

    const [custom, preset] = fetchMock.mock.calls.map(
        ([url]) => new URL(url, 'https://example.test').searchParams,
    );
    expect(custom.get('date_range')).toBe('custom');
    expect(custom.get('format')).toBe('pdf');
    expect(custom.get('start_date')).toBe('2027-02-14');
    expect(custom.get('end_date')).toBe('2027-02-15');
    expect(preset.get('date_range')).toBe('last-7-days');
    expect(preset.get('format')).toBe('csv');
    expect(preset.has('start_date')).toBe(false);
    expect(preset.has('end_date')).toBe(false);
    expect(fetchMock.mock.calls[0][1].headers.Accept).toBe('application/pdf');
    expect(downloadResponseFile).toHaveBeenNthCalledWith(
        1,
        response,
        'admin-archive-report.pdf',
    );
});
