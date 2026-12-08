<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\MonthlyAgencyAnalyticsReportNotification;
use App\Notifications\WeeklyAgencyDigestNotification;
use App\Services\AgencyScheduledReportService;
use App\Services\PlatformSettingsService;
use App\Support\Statuses;
use App\Support\UserNotificationPreferences;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendScheduledAgencyNotifications extends Command
{
    protected $signature = 'agency:send-scheduled-notifications
        {frequency : The notification frequency: weekly or monthly}';

    protected $description = 'Queue opted-in weekly digests or monthly analytics reports for agency users';

    public function handle(AgencyScheduledReportService $reports, PlatformSettingsService $settings): int
    {
        $frequency = strtolower((string) $this->argument('frequency'));

        if (! in_array($frequency, ['weekly', 'monthly'], true)) {
            $this->error('Frequency must be either weekly or monthly.');

            return self::INVALID;
        }

        $eventKey = $frequency === 'weekly' ? PlatformSettingsService::WEEKLY_DIGEST : null;
        if (! $settings->optionalEmailEnabled($eventKey)) {
            $this->info("{$frequency} agency emails are disabled in Platform Settings.");

            return self::SUCCESS;
        }

        $preference = $frequency === 'weekly' ? 'weeklyDigest' : 'monthlyAnalyticsReport';
        [$startsAt, $endsAt] = $this->period($frequency);
        $queued = 0;

        User::query()
            ->where('status', Statuses::USER_ACTIVE)
            ->whereNotNull('agency_id')
            ->whereNotNull('email')
            ->whereNotNull('email_verified_at')
            ->with(['agency', 'roles'])
            ->orderBy('id')
            ->chunkById(100, function ($users) use ($reports, $frequency, $preference, $startsAt, $endsAt, &$queued): void {
                foreach ($users as $user) {
                    $agencyId = (int) $user->agency_id;
                    if (! UserNotificationPreferences::canReceiveScheduledReport($user, $agencyId, $preference)) {
                        continue;
                    }

                    $dispatch = [
                        'user_id' => $user->id,
                        'agency_id' => $agencyId,
                        'frequency' => $frequency,
                        'period_start' => $startsAt->toDateString(),
                    ];
                    $dispatched = DB::transaction(function () use ($dispatch, $reports, $user, $frequency, $agencyId, $startsAt, $endsAt): bool {
                        if (DB::table('agency_scheduled_email_dispatches')->insertOrIgnore($dispatch) === 0) {
                            return false;
                        }

                        $data = $reports->summary($user, $startsAt, $endsAt) + ['agencyId' => $agencyId];
                        $notification = $frequency === 'weekly'
                            ? new WeeklyAgencyDigestNotification($data)
                            : new MonthlyAgencyAnalyticsReportNotification($data);
                        // Persist the job and its dispatch record together when the queue shares this database.
                        $user->notify($notification->beforeCommit());

                        return true;
                    });
                    $queued += (int) $dispatched;
                }
            });

        $this->info("Queued {$queued} {$frequency} agency notification(s).");

        return self::SUCCESS;
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function period(string $frequency): array
    {
        $timezone = (string) config('rikms.scheduled_notifications.timezone', 'Asia/Manila');
        $now = CarbonImmutable::now($timezone);
        $endsAt = $frequency === 'weekly' ? $now->startOfWeek() : $now->startOfMonth();
        $startsAt = $frequency === 'weekly' ? $endsAt->subWeek() : $endsAt->subMonth();

        return [$startsAt, $endsAt];
    }
}
