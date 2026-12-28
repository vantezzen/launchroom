<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Send test email" in Settings → Email (D175).
 */
final class TestEmailNotification extends Notification
{
    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $host = (string) parse_url(config()->string('app.url'), PHP_URL_HOST);

        return (new MailMessage)
            ->subject('Test email from launchroom')
            ->line("This is a test email from launchroom at {$host}.")
            ->line('Invitations, alerts and password resets are sent the same way.');
    }
}
