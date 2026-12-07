import { Loader2 } from 'lucide-react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type { AgencyAdminUser } from '@/types/admin-users';
import { AgencyAdminCoverageWarning } from './AgencyAdminCoverageWarning';

type UserStatusConfirmModalProps = {
    user: AgencyAdminUser | null;
    isSaving: boolean;
    serverError?: string | null;
    onOpenChange: (open: boolean) => void;
    onConfirm: () => void;
};

export function UserStatusConfirmModal({
    user,
    isSaving,
    serverError = null,
    onOpenChange,
    onConfirm,
}: UserStatusConfirmModalProps) {
    const isActive = Boolean(user && user.status !== 'inactive');
    const needsActiveAgency =
        user?.status === 'inactive' && !user.hasActiveAgency;
    const actionLabel = isActive ? 'Deactivate' : 'Activate';

    return (
        <Dialog open={Boolean(user)} onOpenChange={onOpenChange}>
            <DialogContent
                busy={isSaving}
                className="max-h-[calc(100dvh-2rem)] overflow-y-auto rounded-[12px] border-[#e5e7eb] bg-white sm:max-w-[440px]"
            >
                <DialogHeader>
                    <DialogTitle className="text-xl text-[#111827]">
                        {actionLabel} Agency Admin?
                    </DialogTitle>
                    <DialogDescription className="text-[#6a7282]">
                        {isActive
                            ? 'This will prevent the user from accessing the agency administration portal.'
                            : 'This enables the account. Email verification is still required for portal access.'}
                    </DialogDescription>
                </DialogHeader>

                {user && (
                    <p className="rounded-[8px] bg-[#f9fafb] px-3 py-2 text-sm text-[#4a5565]">
                        {user.fullName} - {user.agencyShortName}
                    </p>
                )}

                {isActive && user && <AgencyAdminCoverageWarning user={user} />}

                {needsActiveAgency && (
                    <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
                        Assign this account to an active agency in Edit User
                        before activating it.
                    </p>
                )}

                {serverError && (
                    <p
                        role="alert"
                        className="rounded-[8px] border border-[#fecaca] bg-[#fef2f2] px-3 py-2 text-sm text-[#b91c1c]"
                    >
                        {serverError}
                    </p>
                )}

                <DialogFooter>
                    <button
                        type="button"
                        onClick={() => onOpenChange(false)}
                        disabled={isSaving}
                        className="h-10 rounded-[8px] border border-[#e5e7eb] px-4 text-sm font-medium text-[#4a5565] transition hover:bg-[#f9fafb]"
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        onClick={onConfirm}
                        disabled={isSaving || needsActiveAgency}
                        className={`inline-flex h-10 items-center justify-center gap-2 rounded-[8px] px-4 text-sm font-semibold text-white transition disabled:cursor-wait disabled:opacity-70 ${
                            isActive
                                ? 'bg-[#dc2626] hover:bg-[#b91c1c]'
                                : 'bg-[#1e3a8a] hover:bg-[#1d3478]'
                        }`}
                    >
                        {isSaving && (
                            <Loader2
                                className="size-4 animate-spin"
                                aria-hidden="true"
                            />
                        )}
                        {actionLabel}
                    </button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
