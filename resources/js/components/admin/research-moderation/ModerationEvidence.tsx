import { useCallback, useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import type {
    ExtractedModerationMetadata,
    SubmittedModerationMetadata,
} from '@/lib/admin/moderation-metadata-comparison';
import { apiMessage, fetchApi } from '@/lib/api-client';
import type { DuplicatePublicationBlock } from '@/types/research-moderation';
import type { PriorModerationDecision } from './ModerationDecisionHistory';
import { ModerationDecisionHistory } from './ModerationDecisionHistory';
import { ModerationDocumentViewer } from './ModerationDocumentViewer';
import { ModerationDuplicateEvidence } from './ModerationDuplicateEvidence';
import { ModerationMetadataComparison } from './ModerationMetadataComparison';
import type { ResearchVersionTimeline } from './ModerationVersionTimeline';
import { ModerationVersionTimeline } from './ModerationVersionTimeline';

type Evidence = {
    document: {
        id: number;
        name: string;
        checksum: string | null;
        uploaded_at: string | null;
        uploader: string | null;
    } | null;
    document_issue: string | null;
    publication_block: DuplicatePublicationBlock;
    metadata: SubmittedModerationMetadata & {
        document_type: string | null;
        access_level: string | null;
        publication_year: number | null;
    };
    version_timeline: ResearchVersionTimeline;
    decisions: PriorModerationDecision[];
};

type AiEvidence = {
    authoritative_file: { id: number; checksum: string | null } | null;
    pdf_parsing_result: { status?: string; page_count?: number };
    ai_metadata: ExtractedModerationMetadata & {
        status?: string;
        current_pdf_verified: boolean;
    };
    sdg_classification: { status?: string };
};

const linkClass = 'font-semibold text-blue-800 underline underline-offset-2';
const label = (value: string | null | undefined) =>
    value?.replaceAll('_', ' ') || 'Not available';

export function ModerationEvidence({
    id,
    requiresReview,
    onDocumentOpened,
    onPublicationBlock,
}: {
    id: string;
    requiresReview: boolean;
    onDocumentOpened: (file: { id: number; checksum: string }) => void;
    onPublicationBlock: (block: DuplicatePublicationBlock) => void;
}) {
    const [evidence, setEvidence] = useState<Evidence | null>(null);
    const [ai, setAi] = useState<AiEvidence | null>(null);
    const [evidenceError, setEvidenceError] = useState<string | null>(null);
    const [aiError, setAiError] = useState<string | null>(null);
    const [showPreview, setShowPreview] = useState(false);
    const [retry, setRetry] = useState(0);
    const [aiRetry, setAiRetry] = useState(0);
    const apiPath = `/api/admin/research/${id}`;

    useEffect(() => {
        const controller = new AbortController();
        fetchApi<Evidence>(`${apiPath}/moderation-evidence`, {
            signal: controller.signal,
        })
            .then(({ data }) => {
                if (!controller.signal.aborted) {
                    setEvidence(data);
                    onPublicationBlock(data.publication_block);
                }
            })
            .catch((error: unknown) => {
                if (!controller.signal.aborted) {
                    setEvidenceError(
                        apiMessage(error, 'Unable to load research evidence.'),
                    );
                }
            });

        return () => controller.abort();
    }, [apiPath, onPublicationBlock, retry]);

    useEffect(() => {
        if (!evidence?.document) {
            return;
        }

        const controller = new AbortController();
        fetchApi<AiEvidence>(`${apiPath}/ai-results`, {
            signal: controller.signal,
        })
            .then(({ data }) => setAi(data))
            .catch((error: unknown) => {
                if (!controller.signal.aborted) {
                    setAiError(
                        apiMessage(error, 'Unable to load AI findings.'),
                    );
                }
            });

        return () => controller.abort();
    }, [apiPath, evidence, aiRetry]);

    const document = evidence?.document;
    const markDocumentOpened = useCallback(() => {
        if (document?.checksum) {
            onDocumentOpened({ id: document.id, checksum: document.checksum });
        }
    }, [document, onDocumentOpened]);
    const documentUrl = document
        ? `/admin/research/${id}/moderation-document/${document.id}`
        : null;
    const samePdf =
        document &&
        ai?.authoritative_file?.id === document.id &&
        ai.authoritative_file.checksum === document.checksum;
    const extracted =
        samePdf &&
        ai.ai_metadata.status === 'completed' &&
        ai.ai_metadata.current_pdf_verified
            ? ai.ai_metadata
            : null;
    let comparisonNotice: ReactNode;

    if (!document) {
        comparisonNotice =
            'PDF extraction is unavailable without an authoritative PDF.';
    } else if (aiError) {
        comparisonNotice = (
            <>
                <span role="alert">{aiError}</span>{' '}
                <button
                    type="button"
                    className={linkClass}
                    onClick={() => {
                        setAiError(null);
                        setAiRetry((attempt) => attempt + 1);
                    }}
                >
                    Retry extraction
                </button>
            </>
        );
    } else if (!ai) {
        comparisonNotice = <span role="status">Loading PDF extraction…</span>;
    } else if (!samePdf) {
        comparisonNotice =
            'The authoritative PDF changed. Reopen the review to refresh the evidence.';
    } else if (ai.ai_metadata.status !== 'completed') {
        comparisonNotice = `No completed PDF extraction is available. Status: ${label(ai.ai_metadata.status)}.`;
    } else if (!extracted) {
        comparisonNotice =
            'The completed extraction could not be verified against this PDF.';
    }

    return (
        <section
            aria-label="Research evidence"
            className="mb-4 space-y-3 rounded-xl border border-slate-200 p-4 text-sm text-slate-700"
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="font-semibold text-slate-900">
                    Research evidence
                </h3>
                <a
                    href={`/admin/research/${id}`}
                    target="_blank"
                    rel="noopener noreferrer"
                    className={linkClass}
                >
                    Open full record{' '}
                    <span className="sr-only">(opens in a new tab)</span>
                </a>
            </div>

            {evidenceError ? (
                <div>
                    <p role="alert" className="text-red-700">
                        {evidenceError}
                    </p>
                    <button
                        type="button"
                        className={linkClass}
                        onClick={() => {
                            setEvidenceError(null);
                            setRetry(retry + 1);
                        }}
                    >
                        Retry evidence
                    </button>
                </div>
            ) : !evidence ? (
                <p role="status">Loading research evidence…</p>
            ) : (
                <>
                    {evidence.document && documentUrl ? (
                        <div className="rounded-lg bg-blue-50 p-3">
                            <div className="flex flex-wrap items-center gap-3">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    aria-expanded={showPreview}
                                    onClick={() => setShowPreview(!showPreview)}
                                >
                                    {showPreview
                                        ? 'Hide preview'
                                        : 'Preview main PDF'}
                                </Button>
                                <a
                                    href={documentUrl}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className={linkClass}
                                    onClick={markDocumentOpened}
                                >
                                    Open PDF in a new tab
                                </a>
                            </div>
                            <p className="mt-2 text-xs break-all text-slate-600">
                                {evidence.document.name}
                            </p>
                            {(evidence.document.uploaded_at ||
                                evidence.document.uploader) && (
                                <p className="mt-1 text-xs text-slate-600">
                                    PDF uploaded
                                    {evidence.document.uploader &&
                                        ` by ${evidence.document.uploader}`}
                                    {evidence.document.uploaded_at && (
                                        <>
                                            {' · '}
                                            <time
                                                dateTime={
                                                    evidence.document
                                                        .uploaded_at
                                                }
                                            >
                                                {new Date(
                                                    evidence.document
                                                        .uploaded_at,
                                                ).toLocaleString()}
                                            </time>
                                        </>
                                    )}
                                </p>
                            )}
                            {requiresReview && !evidence.document.checksum && (
                                <p className="mt-2 text-xs text-amber-900">
                                    This PDF has no verified checksum. A
                                    verified main PDF is required before
                                    approval or publication.
                                </p>
                            )}
                            {showPreview && (
                                <ModerationDocumentViewer
                                    key={evidence.document.id}
                                    url={documentUrl}
                                    fileName={evidence.document.name}
                                    onPageViewed={markDocumentOpened}
                                />
                            )}
                        </div>
                    ) : (
                        <p className="text-amber-800">
                            {evidence.document_issue}
                            {requiresReview &&
                                ' Approval and publication require an available main PDF.'}
                        </p>
                    )}

                    <ModerationDuplicateEvidence key={id} researchId={id} />
                    <ModerationMetadataComparison
                        submitted={evidence.metadata}
                        extracted={extracted}
                        notice={
                            comparisonNotice && (
                                <p className="text-xs text-slate-700">
                                    {comparisonNotice}
                                </p>
                            )
                        }
                    />
                    <p className="text-xs text-slate-600">
                        <span className="font-semibold">
                            Access and document type
                        </span>
                        {' · '}
                        {label(evidence.metadata.access_level)}
                        {' · '}
                        {label(evidence.metadata.document_type)}
                    </p>
                    <ModerationVersionTimeline
                        timeline={evidence.version_timeline}
                        selectedId={id}
                    />
                    <ModerationDecisionHistory
                        decisions={evidence.decisions}
                        versions={evidence.version_timeline.versions}
                        selectedId={id}
                    />
                    <details>
                        <summary className="cursor-pointer font-semibold">
                            AI findings
                        </summary>
                        {aiError ? (
                            <div>
                                <p role="alert" className="text-red-700">
                                    {aiError}
                                </p>
                                <button
                                    type="button"
                                    className={linkClass}
                                    onClick={() => {
                                        setAiError(null);
                                        setAiRetry(aiRetry + 1);
                                    }}
                                >
                                    Retry AI findings
                                </button>
                            </div>
                        ) : !evidence.document ? (
                            <p>
                                No authoritative PDF is available for these
                                findings.
                            </p>
                        ) : !ai ? (
                            <p role="status">Loading AI findings…</p>
                        ) : !samePdf ? (
                            <p>
                                AI findings are unavailable for this PDF. Reopen
                                the review to refresh the evidence.
                            </p>
                        ) : (
                            <dl className="mt-2 space-y-1">
                                <div>
                                    <dt className="inline font-medium">
                                        PDF parsing ·{' '}
                                    </dt>
                                    <dd className="inline">
                                        {label(ai.pdf_parsing_result.status)}
                                        {ai.pdf_parsing_result.page_count
                                            ? ` · ${ai.pdf_parsing_result.page_count} pages`
                                            : ''}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="inline font-medium">
                                        Metadata extraction ·{' '}
                                    </dt>
                                    <dd className="inline">
                                        {label(ai.ai_metadata.status)}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="inline font-medium">
                                        SDG classification ·{' '}
                                    </dt>
                                    <dd className="inline">
                                        {label(ai.sdg_classification.status)}
                                    </dd>
                                </div>
                            </dl>
                        )}
                    </details>
                </>
            )}
        </section>
    );
}
