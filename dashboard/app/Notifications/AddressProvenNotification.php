<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells someone whose address was just proven by a password reset what was
 * removed from their account (docs/09 R10).
 */
final class AddressProvenNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $passkeys,
        public readonly int $tokens,
        public readonly bool $twoFactor,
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
            ->subject('Your launchroom email address is confirmed')
            ->line('You set a new password, which confirmed that this address is yours.')
            ->line($this->summary())
            ->line('Your account was made through an invitation link that someone passed on. Whoever had that link could have set these up. Add your own again in Settings.');
    }

    public function summary(): string
    {
        $removed = array_filter([
            match ($this->passkeys) {
                0 => null,
                1 => '1 passkey',
                default => "{$this->passkeys} passkeys",
            },
            $this->twoFactor ? 'two-factor sign-in' : null,
            match ($this->tokens) {
                0 => null,
                1 => '1 token, CLI or AI app sign-in',
                default => "{$this->tokens} tokens, CLI and AI app sign-ins",
            },
        ]);

        return $removed === []
            ? 'All devices were signed out.'
            : 'All devices were signed out, and this was removed from your account: '.implode(', ', $removed).'.';
    }
}
