import { ClipboardCheck, Eye, MoreVertical, ShieldX } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import type { AccessRequestMonitorRecord } from '@/types/access-request-monitor';

type AccessRequestActionsMenuProps = {
    record: AccessRequestMonitorRecord;
    onView: (record: AccessRequestMonitorRecord) => void;
    onAudit?: (record: AccessRequestMonitorRecord) => void;
    onOverrideDeny?: (record: AccessRequestMonitorRecord) => void;
};

export function AccessRequestActionsMenu({
    record,
    onView,
    onAudit,
    onOverrideDeny,
}: AccessRequestActionsMenuProps) {
    const audit =
        record.status === 'approved' || record.status === 'denied'
            ? onAudit
            : undefined;
    const override = record.status === 'approved' ? onOverrideDeny : undefined;

    return (
        <div className="flex justify-end">
            {audit || override ? (
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <button
                            type="button"
                            className="inline-flex h-8 items-center gap-1.5 rounded-[10px] px-2 text-xs font-medium text-[#1e3a8a] transition hover:bg-[#eff6ff]"
                            aria-label={`Actions for ${record.requesterName}: ${record.researchTitle}`}
                        >
                            <MoreVertical
                                className="size-4"
                                aria-hidden="true"
                            />
                            Actions
                        </button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        align="end"
                        className="w-56 rounded-[10px] border-[#e5e7eb] bg-white shadow-[0_12px_30px_rgba(15,23,42,0.14)]"
                    >
                        <DropdownMenuItem onSelect={() => onView(record)}>
                            <Eye className="size-4" aria-hidden="true" />
                            View details
                        </DropdownMenuItem>
                        {audit ? (
                            <DropdownMenuItem onSelect={() => audit(record)}>
                                <ClipboardCheck
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                Audit Decision
                            </DropdownMenuItem>
                        ) : null}
                        {override ? (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem
                                    variant="destructive"
                                    onSelect={() => override(record)}
                                >
                                    <ShieldX
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    Override - Deny
                                </DropdownMenuItem>
                            </>
                        ) : null}
                    </DropdownMenuContent>
                </DropdownMenu>
            ) : (
                <button
                    type="button"
                    onClick={() => onView(record)}
                    className="inline-flex h-8 items-center gap-1.5 rounded-[10px] px-2 text-xs font-medium whitespace-nowrap text-[#1e3a8a] transition hover:bg-[#eff6ff]"
                    aria-label={`View request details for ${record.requesterName}: ${record.researchTitle}`}
                    title="View Request Details"
                >
                    <Eye className="size-4" aria-hidden="true" />
                    View details
                </button>
            )}
        </div>
    );
}
