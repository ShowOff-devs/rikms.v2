export type SubmittedModerationMetadata = {
    title: string;
    authors: string[] | null;
    publication_year: number | null;
    category: string | null;
    keywords: string[] | null;
    abstract: string | null;
};

export type ExtractedModerationMetadata = {
    extracted_title?: string | null;
    extracted_authors?: string[];
    extracted_publication_year?: number | string | null;
    extracted_research_category?: string | null;
    extracted_keywords?: string[];
    extracted_abstract?: string | null;
};

type MetadataValue = string | number | string[] | null | undefined;
type ComparisonStatus =
    | 'match'
    | 'different'
    | 'missing-submitted'
    | 'missing-extraction'
    | 'missing-both'
    | 'unavailable';

function values(value: MetadataValue): string[] {
    const list = Array.isArray(value) ? value : [value ?? ''];

    return list
        .filter(
            (entry) => typeof entry === 'string' || typeof entry === 'number',
        )
        .map((entry) => String(entry).trim())
        .filter(Boolean);
}

function normalized(list: string[], unordered: boolean): string[] {
    const normalizedList = list.map((value) =>
        value.normalize('NFC').replace(/\s+/g, ' ').toLowerCase(),
    );

    return unordered ? normalizedList.sort() : normalizedList;
}

export function compareModerationMetadata(
    submitted: SubmittedModerationMetadata,
    extracted: ExtractedModerationMetadata | null,
) {
    const fields = [
        {
            label: 'Title',
            submitted: submitted.title,
            extracted: extracted?.extracted_title,
        },
        {
            label: 'Authors',
            submitted: submitted.authors,
            extracted: extracted?.extracted_authors,
        },
        {
            label: 'Publication year',
            submitted: submitted.publication_year,
            extracted: extracted?.extracted_publication_year,
        },
        {
            label: 'Category',
            submitted: submitted.category,
            extracted: extracted?.extracted_research_category,
        },
        {
            label: 'Keywords',
            submitted: submitted.keywords,
            extracted: extracted?.extracted_keywords,
            unordered: true,
        },
        {
            label: 'Abstract',
            submitted: submitted.abstract,
            extracted: extracted?.extracted_abstract,
        },
    ];

    return fields.map((field) => {
        const left = values(field.submitted);
        const right = values(field.extracted);
        let status: ComparisonStatus;

        if (!left.length && !right.length && extracted) {
            status = 'missing-both';
        } else if (!left.length) {
            status = 'missing-submitted';
        } else if (!extracted) {
            status = 'unavailable';
        } else if (!right.length) {
            status = 'missing-extraction';
        } else {
            const unordered = field.unordered === true;
            status =
                JSON.stringify(normalized(left, unordered)) ===
                JSON.stringify(normalized(right, unordered))
                    ? 'match'
                    : 'different';
        }

        return {
            label: field.label,
            submitted: left.join(', '),
            extracted: right.join(', '),
            status,
        };
    });
}
