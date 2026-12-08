import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import { SystemActivityPage } from '@/components/admin/system-activity/SystemActivityPage';

const { usePage } = vi.hoisted(() => ({ usePage: vi.fn() }));

vi.mock('@inertiajs/react', () => ({ usePage }));
vi.mock('@/components/admin/layout/AdminLayout', () => ({
    AdminLayout: ({ children }: { children: ReactNode }) => children,
}));

describe('System Activity page', () => {
    it.each([
        [['audit_logs.view'], false],
        [['audit_logs.view', 'notifications.view'], true],
        [['*'], true],
    ] as const)(
        'renders the sections allowed by %j',
        (adminPermissions, showsNotifications) => {
            usePage.mockReturnValue({ props: { auth: { adminPermissions } } });
            const page = renderToStaticMarkup(<SystemActivityPage />);

            expect(page).toMatch(/>Activity Log<\/h2>/);
            expect(page).toContain('Export Activity Log');
            expect(page).not.toContain('No activity logs found');
            expect(page.includes('Clear Notifications')).toBe(
                showsNotifications,
            );
            expect(page.includes('Mark all as read')).toBe(showsNotifications);
        },
    );
});
