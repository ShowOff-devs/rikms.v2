import { expect, it, vi } from 'vitest';
import { fetchApi } from '@/lib/api-client';
import { searchRepository } from '@/lib/repository/repository-service';

vi.mock('@/lib/api-client', () => ({ fetchApi: vi.fn() }));

it('uses server pagination and preserves approved status and missing years', async () => {
    const counts = {
        documentTypes: { 'research-study': 103 },
        years: { 2024: 102 },
        statuses: { approved: 103 },
        sdgs: {},
        accessTypes: {},
        categories: {},
    };
    vi.mocked(fetchApi).mockResolvedValue({
        message: '',
        data: [
            {
                id: 1,
                title: 'Approved record',
                authors: [],
                status: 'approved',
                publication_year: null,
                capabilities: { can_update: false, can_archive: false },
            },
        ],
        meta: {
            pagination: {
                current_page: 2,
                per_page: 100,
                total: 103,
                last_page: 2,
            },
            facets: counts,
            analytics: { counts, total: 103, aiTagged: 0 },
        },
    });

    const result = await searchRepository({
        page: 2,
        perPage: 100,
        sort: 'newest',
        search: '',
        status: 'approved',
        year: 'all',
        documentType: 'all',
        accessType: 'all',
        category: 'all',
        sdg: 'all',
    });

    expect(fetchApi).toHaveBeenCalledWith(
        '/api/agency/research/repository?page=2&per_page=100&sort=newest&status=approved',
        expect.anything(),
    );
    expect(result).toMatchObject({ total: 103, page: 2, totalPages: 2 });
    expect(result.items).toMatchObject([
        {
            status: 'approved',
            year: null,
            capabilities: { canUpdate: false, canArchive: false },
        },
    ]);
    expect(result.facets.years).toEqual([
        { value: 2024, label: '2024', count: 102 },
    ]);
});
