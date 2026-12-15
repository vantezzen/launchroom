<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/**
 * Sent to the new address of an e-mail change (docs/09 R10): the signed link
 * that makes it the account's address. Until it is opened the old address
 * keeps signing in and receiving resets.
 */
final class ConfirmEmailChangeNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $name,
        #[SensitiveParameter]
        public readonly string $url,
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
            ->subject('Confirm your new launchroom e-mail address')
            ->line("Open this link while signed in as {$this->name} to use this address for launchroom.")
            ->action('Confirm the address', $this->url)
            ->line('The link works for 60 minutes. If you didn’t ask for this, ignore this message.');
    }
}
