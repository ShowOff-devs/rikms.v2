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

type ResetPasswordModalProps = {
    user: AgencyAdminUser | null;
    isSaving: boolean;
    serverError?: string | null;
    onOpenChange: (open: boolean) => void;
    onConfirm: () => void;
};

export function ResetPasswordModal({
    user,
    isSaving,
    serverError = null,
    onOpenChange,
    onConfirm,
}: ResetPasswordModalProps) {
    const isInvitation = user?.status === 'pending_activation';

    return (
        <Dialog open={Boolean(user)} onOpenChange={onOpenChange}>
            <DialogContent
                busy={isSaving}
                className="max-h-[calc(100dvh-2rem)] overflow-y-auto rounded-[12px] border-[#e5e7eb] bg-white sm:max-w-[440px]"
            >
                <DialogHeader>
                    <DialogTitle className="text-xl text-[#111827]">
                        {isInvitation
                            ? 'Resend Invitation?'
                            : 'Reset Password?'}
                    </DialogTitle>
                    <DialogDescription className="text-[#6a7282]">
                        {isInvitation
                            ? 'The user can set a password and activate their account using the link.'
                            : 'A password reset link will be sent to the user’s registered email address.'}
                    </DialogDescription>
                </DialogHeader>

                {user && (
                    <p className="rounded-[8px] bg-[#f9fafb] px-3 py-2 text-sm text-[#4a5565]">
                        Send{' '}
                        {isInvitation ? 'invitation' : 'reset instructions'} to{' '}
                        {user.email}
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
                        disabled={isSaving}
                        className="inline-flex h-10 items-center justify-center gap-2 rounded-[8px] bg-[#1e3a8a] px-4 text-sm font-semibold text-white transition hover:bg-[#1d3478] disabled:cursor-wait disabled:opacity-70"
                    >
                        {isSaving && (
                            <Loader2
                                className="size-4 animate-spin"
                                aria-hidden="true"
                            />
                        )}
                        {isInvitation ? 'Send Invitation' : 'Send Reset'}
                    </button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
