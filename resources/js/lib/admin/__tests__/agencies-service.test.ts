import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    archiveAgency,
    getAgencies,
    getAgencyAdminOptions,
    updateAgency,
} from '@/lib/admin/agencies-service';
import { getUnreadSystemNotificationCount } from '@/lib/admin/system-activity-service';

function jsonResponse(data: unknown, meta: unknown = {}) {
    return new Response(JSON.stringify({ message: 'ok', data, meta }), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
    });
}

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('agency management service', () => {
    it('passes server-side filters and preserves pagination and complete summary metadata', async () => {
        const fetchMock = vi.fn().mockResolvedValue(
            jsonResponse(
                [
                    {
                        id: 10,
                        edit_version: 'latest-edit-version',
                        name: 'Research Office',
                        short_name: 'RO',
                        type: 'Government Agency',
                        total_research: 4,
                        status: 'active',
                    },
                ],
                {
                    pagination: {
                        current_page: 2,
                        per_page: 9,
                        total: 19,
                        last_page: 3,
                    },
                    summary: {
                        total_agencies: 25,
                        active_agencies: 20,
                        inactive_agencies: 5,
                        total_research_records: 120,
                    },
                },
            ),
        );
        vi.stubGlobal('fetch', fetchMock);

        const result = await getAgencies({
            page: 2,
            perPage: 9,
            keyword: 'research office',
            type: 'government-agency',
            status: 'active',
            updatedDays: '30',
        });

        expect(fetchMock).toHaveBeenCalledWith(
            '/api/admin/agencies?page=2&per_page=9&keyword=research+office&type=government-agency&status=active&updated_days=30',
            expect.any(Object),
        );
        expect(result.pagination.total).toBe(19);
        expect(result.summary).toEqual({
            totalAgencies: 25,
            activeAgencies: 20,
            inactiveAgencies: 5,
            totalResearchRecords: 120,
        });
        expect(result.agencies[0]?.shortName).toBe('RO');
        expect(result.agencies[0]?.editVersion).toBe('latest-edit-version');
    });

    it('includes the original edit version when saving an agency', async () => {
        const fetchMock = vi.fn().mockResolvedValue(jsonResponse({ id: 10 }));
        vi.stubGlobal('fetch', fetchMock);

        await updateAgency('10', {
            editVersion: 'original-edit-version',
            name: 'Renamed office',
            shortName: 'RO',
            type: 'government-agency',
            status: 'inactive',
        });
        expect(fetchMock).toHaveBeenCalledWith(
            '/api/admin/agencies/10',
            expect.objectContaining({
                method: 'PATCH',
                body: expect.stringContaining(
                    '"edit_version":"original-edit-version"',
                ),
            }),
        );
    });

    it('uses the dedicated assignment-options endpoint', async () => {
        const fetchMock = vi
            .fn()
            .mockResolvedValue(
                jsonResponse([
                    { id: 1, name: 'First Admin', email: 'first@example.test' },
                ]),
            );
        vi.stubGlobal('fetch', fetchMock);

        await expect(getAgencyAdminOptions()).resolves.toEqual([
            { id: '1', fullName: 'First Admin', email: 'first@example.test' },
        ]);
        expect(fetchMock).toHaveBeenCalledWith(
            '/api/admin/agencies/admin-options',
            expect.any(Object),
        );
    });

    it('sends the archive reason with the archive request', async () => {
        const fetchMock = vi
            .fn()
            .mockResolvedValue(
                jsonResponse({ id: 1, archived_at: '2026-12-06' }),
            );
        vi.stubGlobal('fetch', fetchMock);

        await archiveAgency('1', '  Reorganization  ');
        expect(fetchMock).toHaveBeenCalledWith(
            '/api/admin/agencies/1/archive',
            expect.objectContaining({
                body: JSON.stringify({ reason: 'Reorganization' }),
            }),
        );
    });
});

describe('shared admin notification badge service', () => {
    it('uses pagination totals instead of counting one fetched page', async () => {
        const fetchMock = vi
            .fn()
            .mockResolvedValue(
                jsonResponse([], { pagination: { total: 137 } }),
            );
        vi.stubGlobal('fetch', fetchMock);

        await expect(getUnreadSystemNotificationCount()).resolves.toBe(137);
        expect(fetchMock).toHaveBeenCalledWith(
            '/api/admin/system-activity/notifications?status=unread&per_page=1',
            expect.any(Object),
        );
    });
});
