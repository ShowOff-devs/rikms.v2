import { usePage } from '@inertiajs/react';
import { useCallback, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { moderationIssueTypeLabels } from '@/data/research-moderation-options';
import { getAllowedResearchModerationActions } from '@/lib/admin/research-moderation-actions';
import type {
    DuplicatePublicationBlock,
    FlaggedResearchRecord,
    ModerationActionPayload,
} from '@/types/research-moderation';
import { ModerationDecisionPanel } from './ModerationDecisionPanel';
import type { SaveModerationDecision } from './ModerationDecisionPanel';
import { ModerationEvidence } from './ModerationEvidence';

type ReviewResearchRecordModalProps = {
    record: FlaggedResearchRecord | null;
    open: boolean;
    isSaving: boolean;
    onOpenChange: (open: boolean) => void;
    onSave: SaveModerationDecision;
};

export function ReviewResearchRecordModal({
    record,
    open,
    isSaving,
    onOpenChange,
    onSave,
}: ReviewResearchRecordModalProps) {
    const { auth } = usePage().props;
    const [activePane, setActivePane] = useState<'evidence' | 'decision'>(
        'evidence',
    );
    const [documentOpened, setDocumentOpened] =
        useState<ModerationActionPayload['reviewedPdf']>();
    const [publicationBlock, setPublicationBlock] =
        useState<DuplicatePublicationBlock>(null);
    const evidencePane = useRef<HTMLDivElement>(null);
    const markDocumentOpened = useCallback(
        (file: ModerationActionPayload['reviewedPdf']) =>
            setDocumentOpened(file),
        [],
    );

    if (!record) {
        return null;
    }

    const permissions = auth.adminPermissions ?? [];
    const canModerate =
        permissions.includes('*') ||
        permissions.includes('research_moderation.manage');
    const allowed = getAllowedResearchModerationActions(record);

    function showDocumentEvidence() {
        setActivePane('evidence');
        requestAnimationFrame(() => {
            evidencePane.current?.focus();
            evidencePane.current?.scrollTo({ top: 0 });
        });
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                busy={isSaving}
                className="h-[calc(100dvh-1.5rem)] max-w-[calc(100%-1.5rem)] grid-rows-[auto_minmax(0,1fr)] gap-0 overflow-hidden p-0 sm:h-[min(92dvh,900px)] sm:max-w-[1280px]"
            >
                <div className="border-b border-slate-200">
                    <DialogHeader className="px-5 pt-4 pr-12 pb-3 text-left">
                        <DialogTitle className="text-base font-semibold text-slate-900">
                            Review Research Record
                        </DialogTitle>
                        <DialogDescription className="line-clamp-2 break-words text-slate-700">
                            {record.title}
                        </DialogDescription>
                    </DialogHeader>
                    <div
                        role="group"
                        aria-label="Review view"
                        className="flex gap-2 px-5 pb-3 lg:hidden"
                    >
                        <Button
                            type="button"
                            size="sm"
                            variant={
                                activePane === 'evidence'
                                    ? 'default'
                                    : 'outline'
                            }
                            aria-pressed={activePane === 'evidence'}
                            aria-controls="moderation-evidence-pane"
                            onClick={() => setActivePane('evidence')}
                        >
                            Evidence
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant={
                                activePane === 'decision'
                                    ? 'default'
                                    : 'outline'
                            }
                            aria-pressed={activePane === 'decision'}
                            aria-controls="moderation-decision-pane"
                            onClick={() => setActivePane('decision')}
                        >
                            Decision
                        </Button>
                    </div>
                </div>

                <div className="grid min-h-0 min-w-0 grid-rows-[minmax(0,1fr)] lg:grid-cols-[minmax(0,1fr)_350px] xl:grid-cols-[minmax(0,1fr)_380px]">
                    <div
                        id="moderation-evidence-pane"
                        ref={evidencePane}
                        tabIndex={0}
                        role="region"
                        aria-label="Research evidence"
                        className={`min-h-0 min-w-0 overflow-y-auto overscroll-contain p-4 sm:p-5 ${activePane === 'evidence' ? 'block' : 'hidden lg:block'}`}
                    >
                        <ModerationEvidence
                            id={record.id}
                            requiresReview={
                                canModerate &&
                                (allowed.has('approve') ||
                                    allowed.has('publish'))
                            }
                            onDocumentOpened={markDocumentOpened}
                            onPublicationBlock={setPublicationBlock}
                        />
                        <section
                            className="space-y-2 rounded-lg border border-slate-200 bg-white p-4 text-sm text-slate-700"
                            aria-label="Queue context"
                        >
                            <h3 className="font-semibold text-slate-900">
                                Queue context
                            </h3>
                            <p className="text-xs text-slate-600">
                                {moderationIssueTypeLabels[record.issueType]} ·
                                Uploaded by {record.uploadedBy}
                            </p>
                            {record.issueDescription && (
                                <p>{record.issueDescription}</p>
                            )}
                            {record.recommendedAction && (
                                <p className="text-xs text-slate-600">
                                    {record.recommendedAction}
                                </p>
                            )}
                        </section>
                    </div>

                    <div
                        id="moderation-decision-pane"
                        className={`min-h-0 min-w-0 lg:border-l lg:border-slate-200 ${activePane === 'decision' ? 'flex' : 'hidden lg:flex'}`}
                    >
                        <ModerationDecisionPanel
                            record={record}
                            canModerate={canModerate}
                            isSaving={isSaving}
                            documentOpened={documentOpened}
                            publicationBlock={publicationBlock}
                            showEvidence={showDocumentEvidence}
                            onSave={onSave}
                        />
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}
