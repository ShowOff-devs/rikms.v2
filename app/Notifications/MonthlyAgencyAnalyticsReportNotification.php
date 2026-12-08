<?php

namespace App\Notifications;

use App\Models\User;
use App\Services\PlatformSettingsService;
use App\Support\UserNotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MonthlyAgencyAnalyticsReportNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60];

    /**
     * @param  array<string, int|string>  $data
     */
    public function __construct(public array $data)
    {
        $this->afterCommit();
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(User $notifiable): bool
    {
        return app(PlatformSettingsService::class)->optionalEmailEnabled()
            && UserNotificationPreferences::canReceiveScheduledReport(
                $notifiable,
                (int) ($this->data['agencyId'] ?? 0),
                'monthlyAnalyticsReport',
            );
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your monthly RIKMS analytics report')
            ->markdown('emails.agency.monthly-analytics-report', ['data' => $this->data]);
    }
}
