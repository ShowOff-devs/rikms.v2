import { Loader2 } from 'lucide-react';
import { useState } from 'react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type { ManagedAgency } from '@/types/admin-agencies';

type ArchiveAgencyModalProps = {
    agency: ManagedAgency | null;
    isSaving: boolean;
    serverError: string | null;
    onOpenChange: (open: boolean) => void;
    onConfirm: (reason: string) => void;
};

export function ArchiveAgencyModal({
    agency,
    isSaving,
    serverError,
    onOpenChange,
    onConfirm,
}: ArchiveAgencyModalProps) {
    const [reason, setReason] = useState('');

    return (
        <Dialog open={Boolean(agency)} onOpenChange={onOpenChange}>
            <DialogContent
                busy={isSaving}
                className="rounded-[12px] border-[#e5e7eb] bg-white sm:max-w-[440px]"
            >
                <DialogHeader>
                    <DialogTitle className="text-xl text-[#111827]">
                        Archive Agency?
                    </DialogTitle>
                    <DialogDescription className="text-[#6a7282]">
                        This will deactivate the agency and remove assigned
                        agency admins. Research records are retained, and
                        published research is hidden from the public portal.
                    </DialogDescription>
                </DialogHeader>

                {agency && (
                    <p className="rounded-[8px] bg-[#f9fafb] px-3 py-2 text-sm text-[#4a5565]">
                        {agency.name} - {agency.totalResearch.toLocaleString()}{' '}
                        research records
                    </p>
                )}

                <label className="grid gap-1.5 text-sm font-medium text-[#1e2939]">
                    Archive reason (optional)
                    <textarea
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                        maxLength={1000}
                        rows={3}
                        disabled={isSaving}
                        className="rounded-[8px] border border-[#e5e7eb] px-3 py-2"
                    />
                </label>
                {serverError && (
                    <p role="alert" className="text-sm text-[#b91c1c]">
                        {serverError}
                    </p>
                )}

                <DialogFooter>
                    <button
                        type="button"
                        disabled={isSaving}
                        onClick={() => onOpenChange(false)}
                        className="h-10 rounded-[8px] border border-[#e5e7eb] px-4 text-sm font-medium text-[#4a5565] transition hover:bg-[#f9fafb]"
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        onClick={() => onConfirm(reason)}
                        disabled={isSaving}
                        className="inline-flex h-10 items-center justify-center gap-2 rounded-[8px] bg-[#dc2626] px-4 text-sm font-semibold text-white transition hover:bg-[#b91c1c] disabled:cursor-wait disabled:opacity-70"
                    >
                        {isSaving && (
                            <Loader2
                                className="size-4 animate-spin"
                                aria-hidden="true"
                            />
                        )}
                        Archive
                    </button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
