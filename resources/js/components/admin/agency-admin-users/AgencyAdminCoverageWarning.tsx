import type { AgencyAdminUser } from '@/types/admin-users';

export function AgencyAdminCoverageWarning({
    user,
}: {
    user: AgencyAdminUser;
}) {
    const count = user.usableAgencyAdminsCount;

    if (
        user.status !== 'active' ||
        !user.emailVerified ||
        count === undefined ||
        count < 1 ||
        count > 2
    ) {
        return null;
    }

    return (
        <p
            role="status"
            className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800"
        >
            {count === 1
                ? 'This change will leave the agency without an active, verified administrator.'
                : 'This change will leave the agency with one active, verified administrator.'}
        </p>
    );
}
