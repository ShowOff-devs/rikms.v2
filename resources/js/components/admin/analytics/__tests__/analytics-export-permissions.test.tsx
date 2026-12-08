import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, expect, it, vi } from 'vitest';
import { SystemAnalyticsPage } from '@/components/admin/analytics/SystemAnalyticsPage';

const { pageProps } = vi.hoisted(() => ({
    pageProps: { auth: { adminPermissions: [] as string[] } },
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: pageProps }),
}));

vi.mock('@/components/admin/layout/AdminLayout', () => ({
    AdminLayout: ({ children }: { children: ReactNode }) => children,
}));

afterEach(() => vi.unstubAllGlobals());

it.each([
    { permissions: ['analytics.view'], canExport: false },
    { permissions: ['analytics.view', 'analytics.export'], canExport: true },
    { permissions: ['*'], canExport: true },
])(
    'shows export controls according to $permissions',
    ({ permissions, canExport }) => {
        pageProps.auth.adminPermissions = permissions;

        const system = renderToStaticMarkup(<SystemAnalyticsPage />);
        vi.stubGlobal('window', {
            location: { search: '?view=project-reports' },
        });
        const projects = renderToStaticMarkup(<SystemAnalyticsPage />);

        expect(system.includes('Export Analytics Report')).toBe(canExport);
        expect(projects.includes('Export Analytics Report')).toBe(canExport);
        expect(projects).not.toContain('Export PDF');
        expect(projects).not.toContain('Export CSV');

        if (canExport) {
            expect(projects.indexOf('Export Analytics Report')).toBeLessThan(
                projects.indexOf('role="tablist"'),
            );
        }
    },
);
