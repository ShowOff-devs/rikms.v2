import { fetchApi } from '@/lib/api-client';

export type AgencyAiResultSection = {
    result_type: string;
    status: string;
    review_status?: string | null;
    processing_status?: string | null;
    confidence_score?: number | null;
    extracted_title?: string | null;
    extracted_authors?: string[];
    extracted_keywords?: string[];
    extracted_abstract?: string | null;
    extracted_methodology?: string | null;
    extracted_review_of_related_literature?: string | null;
    extracted_theoretical_framework?: string | null;
    extracted_results_and_discussion?: string | null;
    publication_year?: number | string | null;
    research_category?: string | null;
    suggested_sdg_tags?: Array<
        | string
        | {
              sdg?: string;
              label?: string;
              confidence_score?: number;
              reason?: string;
          }
    >;
    primary_sdg?: {
        sdg?: string;
        label?: string;
        confidence_score?: number;
        reason?: string;
    } | null;
    evidence_keywords?: string[];
    page_count?: number | null;
    text_length?: number | null;
    generated_at?: string | null;
    message?: string;
    processing_errors?: string[];
};

export type AgencyAiResults = {
    research_id: number;
    agency_id: number;
    status: string;
    authoritative_file?: {
        id: number;
        checksum: string;
    } | null;
    file_selection_error?: {
        code: string;
        message: string;
    } | null;
    can_apply: boolean;
    current_processing?: AgencyAiProcessingRun;
    manual_metadata_availability?: string | null;
    metadata_evidence?: {
        research_id: number;
        file_id: number;
        checksum: string;
        applied_fields: string[];
    } | null;
    draft_version?: number | null;
    updated_at?: string | null;
    pdf_parsing_result: AgencyAiResultSection;
    ai_metadata: AgencyAiResultSection;
    sdg_classification: AgencyAiResultSection;
};

export type AgencyAiProcessingStage = {
    status:
        | 'queued'
        | 'processing'
        | 'completed'
        | 'failed'
        | 'stalled'
        | 'stale';
    reason?: string;
    updated_at?: string | null;
};

export type AgencyAiProcessingRun = {
    processing_id: string;
    status: AgencyAiProcessingStage['status'];
    queue: string;
    reused: boolean;
    retryable?: boolean;
    metadata_result_state?:
        | 'available'
        | 'missing'
        | 'unavailable'
        | 'unverifiable';
    research_id: number;
    file_id: number;
    queued_at?: string | null;
    started_at?: string | null;
    updated_at?: string | null;
    completed_at?: string | null;
    failed_at?: string | null;
    stages: Record<string, AgencyAiProcessingStage>;
};

type ProcessingPollOptions = {
    signal?: AbortSignal;
    initialDelayMs?: number;
    maximumDelayMs?: number;
    timeoutMs?: number;
    onStatus?: (run: AgencyAiProcessingRun) => void;
};

export type ApplyAgencyAiResultInput = {
    fields: Array<
        | 'title'
        | 'abstract'
        | 'authors'
        | 'keywords'
        | 'category'
        | 'publication_year'
        | 'sdg_tags'
    >;
    notes?: string;
    expected_draft_version?: number | null;
    expected_updated_at?: string | null;
};

export async function getAgencyAiResults(
    researchId: string,
    signal?: AbortSignal,
) {
    const { data } = await fetchApi<AgencyAiResults>(
        `/api/agency/research/${researchId}/ai-results`,
        signal ? { signal } : undefined,
    );

    return data;
}

export async function processAgencyAiResults(
    researchId: string,
    signal?: AbortSignal,
) {
    const { data } = await fetchApi<AgencyAiProcessingRun>(
        `/api/agency/research/${researchId}/ai-results/process`,
        {
            method: 'POST',
            signal,
        },
    );

    return data;
}

export async function getAgencyAiProcessingStatus(
    researchId: string,
    processingId: string,
    signal?: AbortSignal,
) {
    const { data } = await fetchApi<AgencyAiProcessingRun>(
        `/api/agency/research/${researchId}/ai-processing/${encodeURIComponent(processingId)}`,
        { signal },
    );

    return data;
}

function pollingDelay(ms: number, signal?: AbortSignal) {
    return new Promise<void>((resolve, reject) => {
        if (signal?.aborted) {
            reject(
                new DOMException(
                    'AI status polling was cancelled.',
                    'AbortError',
                ),
            );

            return;
        }

        const timer = globalThis.setTimeout(resolve, ms);
        signal?.addEventListener(
            'abort',
            () => {
                globalThis.clearTimeout(timer);
                reject(
                    new DOMException(
                        'AI status polling was cancelled.',
                        'AbortError',
                    ),
                );
            },
            { once: true },
        );
    });
}

export async function waitForAgencyAiProcessing(
    researchId: string,
    initialRun: AgencyAiProcessingRun,
    options: ProcessingPollOptions = {},
) {
    const startedAt = Date.now();
    const timeoutMs = options.timeoutMs ?? 120_000;
    const maximumDelayMs = options.maximumDelayMs ?? 5_000;
    let delayMs = options.initialDelayMs ?? 1_500;
    let run = initialRun;
    options.onStatus?.(run);

    while (run.status === 'queued' || run.status === 'processing') {
        if (Date.now() - startedAt >= timeoutMs) {
            throw new Error(
                'AI processing is still running. You may leave this page and check again later.',
            );
        }

        await pollingDelay(delayMs, options.signal);
        run = await getAgencyAiProcessingStatus(
            researchId,
            run.processing_id,
            options.signal,
        );
        options.onStatus?.(run);
        delayMs = Math.min(maximumDelayMs, Math.ceil(delayMs * 1.5));
    }

    if (run.status === 'failed') {
        throw new Error(
            'AI processing failed. Review the document and retry when the service is available.',
        );
    }

    if (run.status === 'stalled') {
        throw new Error(
            'AI processing stalled. Retry analysis for the current PDF.',
        );
    }

    if (run.status === 'stale') {
        throw new Error(
            'The source PDF changed during AI processing. Run analysis again for the current document.',
        );
    }

    return run;
}

export async function reviewAgencyAiResult(
    researchId: string,
    resultId: string,
    reviewStatus:
        | 'reviewed'
        | 'accepted'
        | 'rejected'
        | 'needs_revision'
        | 'flagged',
    notes?: string,
) {
    return fetchApi(
        `/api/agency/research/${researchId}/ai-results/${resultId}/review`,
        {
            method: 'POST',
            body: JSON.stringify({ review_status: reviewStatus, notes }),
        },
    );
}

export async function applyAgencyAiResult(
    researchId: string,
    resultId: string,
    input: ApplyAgencyAiResultInput,
) {
    return fetchApi(
        `/api/agency/research/${researchId}/ai-results/${resultId}/apply`,
        {
            method: 'POST',
            body: JSON.stringify(input),
        },
    );
}
