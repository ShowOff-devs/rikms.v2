import { afterEach, describe, expect, it, vi } from 'vitest';
import { getAllowedResearchModerationActions } from '@/lib/admin/research-moderation-actions';
import {
    approveAndPublishResearchRecord,
    flagDuplicateResearchMatch,
    getDuplicateResearchMatches,
    getFlaggedResearchRecords,
} from '@/lib/admin/research-moderation-service';
import type { DuplicateResearchMatch } from '@/types/research-moderation';

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('research moderation service', () => {
    it('sends the reviewed PDF identity with a publication decision', async () => {
        const reviewedPdf = { id: 121, checksum: 'a'.repeat(64) };
        const fetchMock = vi.fn().mockResolvedValue(
            Response.json({
                data: {
                    id: 145,
                    title: 'Reviewed research',
                    status: 'published',
                },
            }),
        );
        vi.stubGlobal('fetch', fetchMock);

        await approveAndPublishResearchRecord('145', {
            note: 'Reviewed',
            reviewedPdf,
        });

        expect(fetchMock).toHaveBeenCalledWith(
            '/api/admin/research/145/approve-and-publish',
            expect.objectContaining({
                method: 'POST',
                body: JSON.stringify({
                    notes: 'Reviewed',
                    reviewed_pdf_id: reviewedPdf.id,
                    reviewed_pdf_checksum: reviewedPdf.checksum,
                }),
            }),
        );
    });

    it('uses complete server-side moderation filters and summary metadata', async () => {
        const fetchMock = vi.fn().mockResolvedValue(
            new Response(
                JSON.stringify({
                    message: 'ok',
                    data: [
                        {
                            id: 17,
                            title: 'Policy Review',
                            authors: ['Reviewer'],
                            keywords: ['policy'],
                            publication_year: 2025,
                            category: 'Governance',
                            status: 'rejected',
                            moderation_issue_type: 'policy_noncompliance',
                            moderation_note: 'Policy evidence is incomplete.',
                            agency: { short_name: 'RA' },
                            uploader: {
                                name: 'Agency Admin',
                                role: 'agency_admin',
                            },
                        },
                    ],
                    meta: {
                        pagination: {
                            current_page: 2,
                            per_page: 8,
                            total: 9,
                            last_page: 2,
                        },
                        summary: {
                            flagged_research_records: 9,
                            pending_review: 0,
                            resolved_issues: 0,
                        },
                        filter_options: {
                            agencies: ['RA'],
                            years: ['2025'],
                        },
                    },
                }),
                {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                },
            ),
        );
        vi.stubGlobal('fetch', fetchMock);

        const result = await getFlaggedResearchRecords(
            {
                search: 'Policy Review',
                agency: 'RA',
                issueType: 'policy_noncompliance',
                year: '2025',
                status: 'flagged',
            },
            2,
            8,
        );

        expect(fetchMock).toHaveBeenCalledWith(
            '/api/admin/research?moderation=1&page=2&per_page=8&keyword=Policy+Review&agency=RA&issue_type=policy_noncompliance&year=2025&moderation_status=flagged',
            expect.any(Object),
        );
        expect(result.pagination.total).toBe(9);
        expect(result.summary.flaggedResearchRecords).toBe(9);
        expect(result.records[0]).toMatchObject({
            id: '17',
            status: 'flagged',
            issueType: 'policy_noncompliance',
        });
        expect(
            getAllowedResearchModerationActions(result.records[0]).has(
                'return_to_draft',
            ),
        ).toBe(true);
        expect(
            getAllowedResearchModerationActions({
                officialStatus: 'submitted',
            }).has('return_to_draft'),
        ).toBe(false);
    });

    it('uses recorded workflow events and leaves records with only a creation date undated', async () => {
        const earlier = '2026-09-21T01:00:00Z';
        const later = '2026-09-22T08:00:00Z';
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(
                Response.json({
                    data: [
                        { id: 1, status: 'submitted', submitted_at: later },
                        {
                            id: 2,
                            status: 'rejected',
                            moderated_at: later,
                            submitted_at: earlier,
                        },
                        {
                            id: 3,
                            status: 'submitted',
                            moderated_at: earlier,
                            submitted_at: later,
                        },
                        { id: 4, status: 'submitted', created_at: earlier },
                    ].map((record) => ({
                        title: 'Research record',
                        ...record,
                    })),
                    meta: { summary: {} },
                }),
            ),
        );

        const { records } = await getFlaggedResearchRecords();

        expect(records.map((record) => record.lastWorkflowEvent)).toEqual([
            { label: 'Submitted', timestamp: later },
            { label: 'Last moderated', timestamp: later },
            { label: 'Submitted', timestamp: later },
            undefined,
        ]);
    });

    it('loads record-specific duplicate evidence with the score components', async () => {
        const signals = {
            exactTitle: true,
            titleSimilarity: 100,
            titlePoints: 90,
            sameYear: false,
            sharedAuthorKeys: ['test author'],
        };
        const fetchMock = vi.fn().mockResolvedValue(
            Response.json({
                data: [
                    {
                        id: '10:20',
                        original_research_id: 10,
                        matching_research_id: 20,
                        similarityScore: 95,
                        signals,
                    },
                ],
                meta: {
                    pagination: { current_page: 2, last_page: 2, total: 6 },
                },
            }),
        );
        vi.stubGlobal('fetch', fetchMock);

        const { matches, pagination } = await getDuplicateResearchMatches(2, {
            researchId: '20',
        });

        expect(fetchMock).toHaveBeenCalledWith(
            '/api/admin/research/20/moderation-duplicates?page=2',
            expect.any(Object),
        );
        expect(matches[0]).toMatchObject({
            originalResearchId: '10',
            matchingResearchId: '20',
            similarityScore: 95,
            signals,
        });
        expect(pagination.current_page).toBe(2);
    });

    it('flags a duplicate pair through the dedicated review endpoint', async () => {
        const fetchMock = vi.fn().mockResolvedValue(
            new Response(
                JSON.stringify({
                    message: 'Duplicate match flagged for review.',
                    data: {
                        pair_key: '10:20',
                        matching_research_id: 20,
                    },
                }),
                {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                },
            ),
        );
        vi.stubGlobal('fetch', fetchMock);
        const match: DuplicateResearchMatch = {
            id: '10:20',
            originalResearchId: '10',
            matchingResearchId: '20',
            originalTitle: 'Original research',
            matchingTitle: 'Matching research',
            originalAgency: 'Agency A',
            matchingAgency: 'Agency B',
            originalStatus: 'published',
            matchingStatus: 'published',
            similarityScore: 100,
            detectedAt: '2026-09-22T00:00:00.000Z',
        };

        await flagDuplicateResearchMatch(
            match,
            'Exact title requires a manual duplicate review.',
        );

        expect(fetchMock).toHaveBeenCalledWith(
            '/api/admin/research-moderation/duplicates/flag',
            expect.objectContaining({
                method: 'POST',
                body: JSON.stringify({
                    original_research_id: 10,
                    matching_research_id: 20,
                    notes: 'Exact title requires a manual duplicate review.',
                }),
            }),
        );
    });
});
