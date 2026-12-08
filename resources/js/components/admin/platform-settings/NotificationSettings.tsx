import { Bell, Mail, ShieldCheck } from 'lucide-react';
import type { PlatformSettings } from '@/types/platform-settings';
import { SectionCard, ToggleRow } from './platform-settings-controls';

type NotificationSettingsProps = {
    settings: PlatformSettings['notifications'];
    onChange: (settings: Partial<PlatformSettings['notifications']>) => void;
};

export function NotificationSettings({
    settings,
    onChange,
}: NotificationSettingsProps) {
    return (
        <SectionCard
            title="Notification Settings"
            icon={Bell}
            iconClassName="bg-[#dcfce7] text-[#16a34a]"
        >
            <div className="space-y-4">
                <ToggleRow
                    title="Enable System Notifications"
                    description="Allows optional in-app workflow notifications. Essential notices stay enabled."
                    icon={Bell}
                    checked={settings.systemNotificationsEnabled}
                    onChange={(systemNotificationsEnabled) =>
                        onChange({ systemNotificationsEnabled })
                    }
                />
                <ToggleRow
                    title="Enable Email Notifications"
                    description="Allows research-owner alerts and scheduled agency emails. Mail transport is configured by the deployment."
                    icon={Mail}
                    checked={settings.emailNotificationsEnabled}
                    onChange={(emailNotificationsEnabled) =>
                        onChange({ emailNotificationsEnabled })
                    }
                />
                <ToggleRow
                    title="Enable Security Alerts"
                    description="Allows account security notices in the agency inbox when system notifications are enabled. Security logging stays active."
                    icon={ShieldCheck}
                    checked={settings.securityAlertsEnabled}
                    onChange={(securityAlertsEnabled) =>
                        onChange({ securityAlertsEnabled })
                    }
                />
            </div>

            <div className="mt-5">
                <div className="text-xs leading-4 font-semibold text-[#4a5565]">
                    Notification Events
                </div>
                <div className="mt-4 space-y-2">
                    <ToggleRow
                        title="Access request submitted"
                        description="Allows staff alerts and research-owner emails for new requests through enabled channels."
                        checked={settings.notifyAccessRequestSubmitted}
                        onChange={(notifyAccessRequestSubmitted) =>
                            onChange({ notifyAccessRequestSubmitted })
                        }
                    />
                    <ToggleRow
                        title="Research published"
                        description="Allows agency inbox alerts when research is published and system notifications are enabled."
                        checked={settings.notifyResearchPublished}
                        onChange={(notifyResearchPublished) =>
                            onChange({ notifyResearchPublished })
                        }
                    />
                    <ToggleRow
                        title="Weekly activity digest"
                        description="Allows weekly agency digests when email, deployment scheduling, and recipient opt-in are enabled."
                        checked={settings.notifyWeeklyActivityDigest}
                        onChange={(notifyWeeklyActivityDigest) =>
                            onChange({ notifyWeeklyActivityDigest })
                        }
                    />
                </div>
            </div>
        </SectionCard>
    );
}
