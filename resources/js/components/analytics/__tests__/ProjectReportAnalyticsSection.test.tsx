import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, expect, it, vi } from 'vitest';
import { AgencyAnalyticsPage } from '@/components/analytics/AgencyAnalyticsPage';
import { DistributionChart } from '@/components/analytics/ProjectReportAnalyticsSection';

vi.mock('@inertiajs/react', () => ({ Head: () => null, router: {} }));
vi.mock('@/components/agency/AgencyAdminLayout', () => ({
    default: ({ children }: { children: ReactNode }) => children,
}));
vi.mock('@/lib/auth/agency-auth', () => ({ useAgencySession: () => ({}) }));

afterEach(() => vi.unstubAllGlobals());

it('uses the reported share for bar widths, including an empty track at zero', () => {
    const markup = renderToStaticMarkup(
        <DistributionChart
            title="Report Completeness"
            description="Share of matching reports"
            data={[
                { key: 'incomplete', count: 14, percentage: 66.67 },
                { key: 'complete', count: 7, percentage: 33.33 },
                { key: 'not_started', count: 0, percentage: 0 },
            ]}
            labels={{}}
            emptyMessage="No matching reports"
            tone="blue"
        />,
    );

    expect(markup.match(/width:[\d.]+%/gu)).toEqual([
        'width:66.67%',
        'width:33.33%',
        'width:0%',
    ]);
});

it.each(['', '?view=project-reports'])(
    'places the only export button above the tabs for "%s"',
    (search) => {
        vi.stubGlobal('window', { location: { search } });
        const markup = renderToStaticMarkup(<AgencyAnalyticsPage />);

        expect(markup.match(/Export Report/gu)).toHaveLength(1);
        expect(markup.indexOf('Export Report')).toBeLessThan(
            markup.indexOf('role="tablist"'),
        );
        expect(markup).not.toMatch(/Export PDF|Export CSV/u);
    },
);
