import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it, vi } from 'vitest';
import { AccessRequestsStatusChart } from '@/components/analytics/AccessRequestsStatusChart';

it('renders all supported statuses and a fallback for an unexpected status', () => {
    const data = {
        approved: 1,
        pending: 1,
        denied: 1,
        expired: 1,
        cancelled: 1,
        reassigned: 5,
    };
    const markup = renderToStaticMarkup(
        <AccessRequestsStatusChart data={data} onSelect={vi.fn()} />,
    );

    for (const label of [
        'Approved',
        'Pending',
        'Denied',
        'Expired',
        'Cancelled',
    ]) {
        expect(markup).toContain(`title="${label}: 1"`);
    }

    expect(markup).toContain('title="Other status: 5"');
    expect(markup).toContain('width:50%');
});
