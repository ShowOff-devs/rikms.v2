import { afterEach, describe, expect, it, vi } from 'vitest';
import { fetchApi } from '@/lib/api-client';
import {
    agencyNotificationsChanged,
    agencyNotificationsPath,
    getAgencyNotificationsPage,
    markAllAgencyNotificationsRead,
    updateAgencyNotificationReadState,
} from '@/lib/notifications/notification-service';

vi.mock('@/lib/api-client', () => ({ fetchApi: vi.fn() }));

afterEach(() => {
    vi.unstubAllGlobals();
    vi.resetAllMocks();
});

describe('agency notification pagination paths', () => {
    it('includes page size search and unread state', () => {
        expect(
            agencyNotificationsPath({
                page: 3,
                perPage: 25,
                search: '  budget review  ',
                filter: 'unread',
            }),
        ).toBe(
            '/api/agency/notifications?page=3&per_page=25&search=budget+review&status=unread',
        );
    });

    it('sends notification categories to the paginated endpoint', () => {
        expect(
            agencyNotificationsPath({
                page: 1,
                perPage: 10,
                filter: 'access-request',
            }),
        ).toBe(
            '/api/agency/notifications?page=1&per_page=10&category=access-request',
        );
    });
});

describe('agency notification bell data', () => {
    it('preserves the inbox unread count when the latest notification is read', async () => {
        vi.mocked(fetchApi).mockResolvedValue({
            message: '',
            data: [{ id: 1, type: 'research.created', status: 'read' }],
            meta: {
                notification_counts: { total: 6, unread: 1, actionable: 0 },
            },
        });

        const result = await getAgencyNotificationsPage({ perPage: 5 });

        expect(result.notifications[0].isRead).toBe(true);
        expect(result.counts.unread).toBe(1);
    });

    it('signals the bell to refresh after successful read-state changes', async () => {
        const dispatchEvent = vi.fn();
        vi.stubGlobal('window', { dispatchEvent });
        vi.mocked(fetchApi)
            .mockResolvedValueOnce({ message: '', data: {}, meta: {} })
            .mockResolvedValueOnce({ message: '', data: {}, meta: {} })
            .mockRejectedValueOnce(new Error('Failed'));

        await updateAgencyNotificationReadState('1', true);
        await markAllAgencyNotificationsRead();
        await expect(
            updateAgencyNotificationReadState('1', false),
        ).rejects.toThrow('Failed');

        expect(dispatchEvent).toHaveBeenCalledTimes(2);
        expect(dispatchEvent.mock.calls.map(([event]) => event.type)).toEqual([
            agencyNotificationsChanged,
            agencyNotificationsChanged,
        ]);
    });
});
