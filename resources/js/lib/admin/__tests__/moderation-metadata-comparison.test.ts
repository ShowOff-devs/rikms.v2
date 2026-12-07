import { describe, expect, it } from 'vitest';
import { compareModerationMetadata } from '@/lib/admin/moderation-metadata-comparison';

const submitted = {
    title: 'Regional  food systems',
    authors: ['Maria Reyes', 'Ana Cruz'],
    publication_year: 2025,
    category: 'Agriculture',
    keywords: ['Farming', 'Food security'],
    abstract: null,
};

describe('moderation metadata comparison', () => {
    it('ignores formatting and keyword order while preserving author order', () => {
        const rows = compareModerationMetadata(submitted, {
            extracted_title: ' Regional food systems ',
            extracted_authors: ['Ana Cruz', 'Maria Reyes'],
            extracted_publication_year: '2025',
            extracted_research_category: 'Environmental science',
            extracted_keywords: [' food security ', 'FARMING'],
            extracted_abstract: 'An extracted abstract.',
        });

        expect(rows.map(({ status }) => status)).toEqual([
            'match',
            'different',
            'match',
            'different',
            'match',
            'missing-submitted',
        ]);
    });

    it('distinguishes an unavailable extraction from a completed extraction with missing fields', () => {
        const unavailable = compareModerationMetadata(submitted, null);
        const incomplete = compareModerationMetadata(submitted, {});

        expect(unavailable[0].status).toBe('unavailable');
        expect(unavailable[5].status).toBe('missing-submitted');
        expect(incomplete[0].status).toBe('missing-extraction');
        expect(incomplete[5].status).toBe('missing-both');
    });
});
