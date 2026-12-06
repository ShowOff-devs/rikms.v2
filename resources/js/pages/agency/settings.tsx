import { AgencySettingsPage } from '@/components/settings/AgencySettingsPage';

export default function AgencySettingsRoute({
    strongPasswordRequired,
}: {
    strongPasswordRequired: boolean;
}) {
    return (
        <AgencySettingsPage strongPasswordRequired={strongPasswordRequired} />
    );
}
