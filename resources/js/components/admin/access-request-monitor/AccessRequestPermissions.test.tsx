import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it } from 'vitest';
import type { AccessRequestMonitorRecord } from '@/types/access-request-monitor';
import { AccessRequestActionsMenu } from './AccessRequestActionsMenu';
import { AccessRequestMonitorHeader } from './AccessRequestMonitorHeader';
import { AccessRequestMonitorTable } from './AccessRequestMonitorTable';

const record: AccessRequestMonitorRecord = {
    id: '1',
    status: 'approved',
    researchId: '2',
    researchTitle: 'Research title',
    requesterName: 'Requester',
    requesterEmail: 'requester@example.test',
    organization: 'Research institute',
    agencyId: '3',
    agencyName: 'Research agency',
    agencyShortName: 'RA',
    requestDate: '',
};

const action = () => {};

it('allows viewing without rendering management controls', () => {
    const markup = renderToStaticMarkup(
        <>
            <AccessRequestMonitorHeader />
            <AccessRequestMonitorTable
                records={[record]}
                isLoading={false}
                currentPage={1}
                totalPages={1}
                totalResults={1}
                rowsPerPage={8}
                onPageChange={action}
                onView={action}
            />
        </>,
    );

    expect(markup).toContain('View Request Details');
    const row = markup.match(/<tbody>(.*?)<\/tbody>/)?.[1] ?? '';
    expect(row.match(/<button\b/g)).toHaveLength(1);
    expect(markup).not.toContain('aria-haspopup="menu"');
    expect(markup).not.toContain('Export Access Report');
});

it('renders a single Actions trigger when management actions are available', () => {
    const markup = renderToStaticMarkup(
        <>
            <AccessRequestMonitorHeader onExport={action} />
            <AccessRequestActionsMenu
                record={record}
                onView={action}
                onAudit={action}
                onOverrideDeny={action}
            />
        </>,
    );

    expect(markup).toContain('aria-haspopup="menu"');
    expect(markup).toContain('Actions for Requester');
    expect(markup).not.toContain('View request details for');
    expect(markup).toContain('Export Access Report');
});
