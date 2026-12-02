<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SuperAdminEmailChange extends Notification
{
    public function __construct(public readonly ?string $confirmationUrl = null) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject('RIKMS Super Admin email change request');

        if ($this->confirmationUrl !== null) {
            return $mail
                ->line('Sign in to RIKMS with your current account, then open this link to verify your new email address. The link expires in 30 minutes.')
                ->action('Verify new email address', $this->confirmationUrl);
        }

        return $mail
            ->line('A change was requested for the email address on your Super Admin account.')
            ->line('If you did not request this change, change your password immediately and contact your system operator.');
    }
}
