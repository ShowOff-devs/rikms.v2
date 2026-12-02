import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it, vi } from 'vitest';
import { ArchiveFilters } from '@/components/archive/ArchiveFilters';
import { ArchivePagination } from '@/components/archive/ArchivePagination';
import { DeleteArchivedResearchModal } from '@/components/archive/DeleteArchivedResearchModal';
import { fetchApi } from '@/lib/api-client';
import {
    getArchiveActivity,
    getArchivedResearch,
} from '@/lib/archive/archive-service';

vi.mock('@/lib/api-client', () => ({ fetchApi: vi.fn() }));
vi.mock('@/components/ui/dialog', () => {
    const Wrapper = ({ children }: { children: React.ReactNode }) => (
        <div>{children}</div>
    );

    return {
        Dialog: Wrapper,
        DialogContent: Wrapper,
        DialogDescription: Wrapper,
        DialogHeader: Wrapper,
        DialogTitle: Wrapper,
    };
});

it('explains that archive removal retains the record and files', () => {
    const markup = renderToStaticMarkup(
        <DeleteArchivedResearchModal
            record={{
                id: 'research-1',
                title: 'Archived report',
                authors: [],
                year: 2018,
                archiveDate: '2018-01-01',
                archivedBy: 'Agency Admin',
                status: 'archived',
                documentType: 'research-study',
                agency: 'Test agency',
                canRestore: true,
                canDelete: true,
            }}
            open
            isLoading={false}
            onOpenChange={vi.fn()}
            onConfirm={vi.fn()}
        />,
    );
    expect(markup).toContain('record and its files are retained');
    expect(markup).toContain('cannot restore it through this archive');
    expect(markup).toContain('Remove from Archive');
    expect(markup).not.toContain('permanently');
});

it('requests the selected archive page and encodes server-side filters', async () => {
    vi.mocked(fetchApi).mockResolvedValueOnce({
        message: '',
        data: [],
        meta: { years: [2032, 2018] },
    });
    await expect(
        getArchivedResearch(
            {
                search: 'test & report',
                documentType: 'terminal-report',
                date: 'year-2018',
            },
            5,
            25,
        ),
    ).resolves.toMatchObject({ meta: { years: [2032, 2018] } });
    expect(fetchApi).toHaveBeenLastCalledWith(
        '/api/agency/archive/research?page=5&per_page=25&keyword=test+%26+report&document_type=terminal-report&year=2018',
        expect.any(Object),
    );
});

it('reads retained deletion events from the server and preserves missing actor information', async () => {
    vi.mocked(fetchApi).mockResolvedValueOnce({
        message: '',
        data: [
            {
                id: 7,
                event: 'agency.research.deleted',
                title: 'A report',
                actor_name: null,
                occurred_at: null,
            },
        ],
        meta: { pagination: { current_page: 2 } },
    });
    await expect(getArchiveActivity(2)).resolves.toMatchObject({
        activities: [
            {
                id: '7',
                type: 'research-deleted',
                performedBy: 'Actor unavailable',
            },
        ],
        pagination: { current_page: 2 },
    });
});

it('renders historical and future years and bounds the page controls', () => {
    const filters = renderToStaticMarkup(
        <ArchiveFilters
            filters={{ search: '', documentType: 'all', date: 'all' }}
            years={[2032, 2018]}
            hasActiveFilters={false}
            onFiltersChange={vi.fn()}
            onClearFilters={vi.fn()}
        />,
    );
    expect(filters).toContain('year-2032');
    expect(filters).toContain('year-2018');
    expect(filters).not.toContain('year-2026');
    const page = renderToStaticMarkup(
        <ArchivePagination
            currentPage={500}
            totalPages={1000}
            rowsPerPage={25}
            totalItems={25000}
            startItem={12476}
            endItem={12500}
            onPageChange={vi.fn()}
            onRowsPerPageChange={vi.fn()}
        />,
    );
    expect(page.match(/<button/g)).toHaveLength(7);
    expect(page).toContain('aria-current="page"');
});
