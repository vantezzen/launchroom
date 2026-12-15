<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the current address when someone asks to change an account's
 * e-mail, and again once the new address is confirmed (review L6), so a
 * hijacked session can't move an account away silently.
 */
final class EmailChangedNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $name,
        public readonly bool $pending = false,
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
        if ($this->pending) {
            return (new MailMessage)
                ->subject('Someone asked to change your launchroom e-mail address')
                ->line("Someone signed in as {$this->name} asked to move the account to another e-mail address. Nothing changes until the new address is confirmed.")
                ->line('If this wasn’t you, change your password and contact your launchroom instance owner right away.');
        }

        return (new MailMessage)
            ->subject('Your launchroom e-mail address was changed')
            ->line("The e-mail address of the launchroom account {$this->name} was just changed, and this address no longer signs in.")
            ->line('If this wasn’t you, contact your launchroom instance owner right away.');
    }
}
