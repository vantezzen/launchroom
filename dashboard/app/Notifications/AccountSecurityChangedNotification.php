<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the account's owner that a way of signing in changed (password,
 * two-factor, recovery codes, passkeys; docs/09 R10), so a change made from
 * a stolen session doesn't go unnoticed. Other sessions were signed out.
 */
final class AccountSecurityChangedNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $change,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your launchroom sign-in changed')
            ->line("{$this->change} Other devices were signed out.")
            ->line('If this wasn’t you, reset your password and contact your launchroom instance owner right away.');
    }
}
