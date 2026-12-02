import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import { ArchivedResearchActions } from '@/components/archive/ArchivedResearchActions';
import type { ArchivedResearch } from '@/types/archive';

const record: ArchivedResearch = {
    id: 'research-1',
    title: 'Archive governance fixture',
    authors: ['RIKMS Test'],
    year: 2026,
    archiveDate: '2026-11-24',
    archivedBy: 'Agency Administrator',
    status: 'archived',
    originalStatus: 'draft',
    documentType: 'research-study',
    agency: 'Test Agency',
    canRestore: false,
    canDelete: false,
};

describe('ArchivedResearchActions', () => {
    it('does not render mutation controls for a system-controlled archive', () => {
        const markup = renderToStaticMarkup(
            <ArchivedResearchActions
                record={record}
                onRestore={vi.fn()}
                onDelete={vi.fn()}
            />,
        );

        expect(markup).toContain('System controlled');
        expect(markup).not.toContain('Restore');
        expect(markup).not.toContain('Delete');
    });

    it('renders only capabilities granted by the server', () => {
        const markup = renderToStaticMarkup(
            <ArchivedResearchActions
                record={{ ...record, canRestore: true }}
                onRestore={vi.fn()}
                onDelete={vi.fn()}
            />,
        );

        expect(markup).toContain('Restore');
        expect(markup).not.toContain('Delete');
    });
});
