import { GitCompareArrows } from 'lucide-react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type { DuplicateResearchMatch } from '@/types/research-moderation';
import { DuplicateMatchEvidence } from './DuplicateMatchEvidence';

type DuplicateComparisonModalProps = {
    match: DuplicateResearchMatch | null;
    open: boolean;
    isSaving: boolean;
    onOpenChange: (open: boolean) => void;
    onFlagForReview: (match: DuplicateResearchMatch) => void;
    onMarkNotDuplicate: (match: DuplicateResearchMatch) => void;
};

export function DuplicateComparisonModal({
    match,
    open,
    isSaving,
    onOpenChange,
    onFlagForReview,
    onMarkNotDuplicate,
}: DuplicateComparisonModalProps) {
    if (!match) {
        return null;
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!isSaving) {
                    onOpenChange(next);
                }
            }}
        >
            <DialogContent className="rounded-[14px] border-[#e5e7eb] bg-white sm:max-w-[880px]">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2 text-xl text-[#111827]">
                        <GitCompareArrows
                            className="size-5 text-[#ca3500]"
                            aria-hidden="true"
                        />
                        Duplicate Research Comparison
                    </DialogTitle>
                    <DialogDescription className="text-[#6a7282]">
                        Compare duplicate indicators before escalating or
                        dismissing the match.
                    </DialogDescription>
                </DialogHeader>

                <div className="max-h-[68vh] overflow-y-auto pr-1">
                    <DuplicateMatchEvidence match={match} />
                </div>

                <DialogFooter>
                    <button
                        type="button"
                        disabled={isSaving}
                        onClick={() => onOpenChange(false)}
                        className="h-10 rounded-[10px] border border-[#e5e7eb] bg-white px-4 text-sm font-medium text-[#4a5565] transition hover:bg-[#f9fafb]"
                    >
                        Close
                    </button>
                    <button
                        type="button"
                        disabled={isSaving}
                        onClick={() => onMarkNotDuplicate(match)}
                        className="h-10 rounded-[10px] border border-[#e5e7eb] bg-white px-4 text-sm font-semibold text-[#4a5565] transition hover:bg-[#f9fafb]"
                    >
                        Mark Not Duplicate
                    </button>
                    <button
                        type="button"
                        disabled={isSaving}
                        onClick={() => onFlagForReview(match)}
                        className="h-10 rounded-[10px] bg-[#ca3500] px-4 text-sm font-semibold text-white transition hover:bg-[#9f2d00]"
                    >
                        Flag for Review
                    </button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
