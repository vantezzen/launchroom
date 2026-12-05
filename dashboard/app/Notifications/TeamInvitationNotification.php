<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\TeamRole;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/**
 * The invitation e-mail (U28): who invited you to which team, as what and
 * what that role can do, one line on what launchroom is, the link and when
 * it expires. Its own plain templates (`mail.team-invitation`), so neither
 * part carries the framework's greeting or "trouble clicking" footer. The
 * token travels only here; the queued payload is encrypted (docs/10 §2.1).
 */
final class TeamInvitationNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $teamName,
        public readonly string $inviterName,
        public readonly TeamRole $role,
        #[SensitiveParameter]
        private readonly string $token,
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
        $days = config()->integer('launchroom.invitations.ttl_days');
        $role = strtolower($this->role->label());

        return (new MailMessage)
            ->subject("{$this->inviterName} invited you to {$this->teamName} on launchroom")
            ->line("{$this->inviterName} invited you to join {$this->teamName} as {$this->article($role)} {$role}.")
            ->line("As {$this->article($role)} {$role} you {$this->canDo()}.")
            ->line("launchroom is where {$this->teamName} deploys its apps and databases, on servers the team runs itself.")
            ->action("Join {$this->teamName}", route('invitations.show', ['token' => $this->token]))
            ->line("The link works once and expires in {$days} days. If you didn’t expect this, you can ignore it.")
            ->view(['html' => 'mail.team-invitation', 'text' => 'mail.team-invitation-text'], [
                'teamName' => $this->teamName,
                'host' => (string) parse_url(config()->string('app.url'), PHP_URL_HOST),
            ]);
    }

    private function article(string $word): string
    {
        return in_array($word[0] ?? '', ['a', 'e', 'i', 'o', 'u'], true) ? 'an' : 'a';
    }

    /** What the role can do (TeamRole::summary(), worded for "As a … you …"). */
    private function canDo(): string
    {
        return match ($this->role) {
            TeamRole::Owner => 'have full access, team settings included',
            TeamRole::Admin => 'can manage servers, members, backups and projects',
            TeamRole::Developer => 'can deploy and edit projects',
            TeamRole::Viewer => 'can see everything without changing it',
        };
    }
}
