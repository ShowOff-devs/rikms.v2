<?php

namespace App\Notifications;

use App\Models\User;
use App\Services\PlatformSettingsService;
use App\Support\UserNotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WeeklyAgencyDigestNotification extends Notification implements ShouldQueue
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
        return app(PlatformSettingsService::class)->optionalEmailEnabled(PlatformSettingsService::WEEKLY_DIGEST)
            && UserNotificationPreferences::canReceiveScheduledReport(
                $notifiable,
                (int) ($this->data['agencyId'] ?? 0),
                'weeklyDigest',
            );
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your weekly RIKMS agency digest')
            ->markdown('emails.agency.weekly-digest', ['data' => $this->data]);
    }
}
