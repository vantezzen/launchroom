<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Canvas\EnvironmentSummaryData;
use App\Data\Canvas\ProjectSummaryData;
use App\Data\Projects\TeamWelcomeData;
use App\Enums\EnvironmentKind;
use App\Enums\TeamRole;
use App\Models\Membership;
use App\Models\Project;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Whether to greet a member on Projects (U26): they joined $team through an
 * invitation in the last two weeks and haven't dismissed the card. Team
 * creators and the instance owner never see it (no accepted invitation).
 */
final readonly class TeamWelcome
{
    public const int DAYS = 14;

    /**
     * Who added you and what the role lets you do, in two sentences.
     */
    public static function line(TeamRole $role, ?string $inviter): string
    {
        $as = match ($role) {
            TeamRole::Owner => 'an owner',
            TeamRole::Admin => 'an admin',
            TeamRole::Developer => 'a developer',
            TeamRole::Viewer => 'a viewer',
        };
        $can = match ($role) {
            TeamRole::Owner => 'You have full access, team settings included.',
            TeamRole::Admin => 'You manage servers, members, backups and projects.',
            TeamRole::Developer => 'You deploy and edit projects.',
            TeamRole::Viewer => 'You can see everything without changing it.',
        };

        return ($inviter === null ? "You joined as {$as}." : "{$inviter} added you as {$as}.").' '.$can;
    }

    /**
     * @param  list<ProjectSummaryData>  $summaries  ProjectSummaries::for($team), most recent first
     */
    public function for(Team $team, User $user, array $summaries): ?TeamWelcomeData
    {
        $membership = Membership::query()
            ->where('team_id', $team->id)
            ->where('user_id', $user->id)
            ->whereNull('welcomed_at')
            ->where('created_at', '>=', now()->subDays(self::DAYS))
            ->first();

        if (! $membership instanceof Membership) {
            return null;
        }

        $email = User::query()->whereKey($user->id)->value('email');
        $email = is_string($email) ? $email : '';
        $invitation = TeamInvitation::query()
            ->where('team_id', $team->id)
            ->whereRaw('lower(email) = ?', [Str::lower($email)])
            ->whereNotNull('accepted_at')
            ->with('inviter:id,name')
            ->latest('accepted_at')
            ->first();

        if (! $invitation instanceof TeamInvitation) {
            return null;
        }

        $project = $summaries[0] ?? null;
        $production = $project === null ? null : collect($project->environments)->first(static fn (EnvironmentSummaryData $environment): bool => $environment->kind === EnvironmentKind::Production);

        return new TeamWelcomeData(
            teamName: $team->name,
            line: self::line($membership->role, $invitation->inviter?->name),
            canCreateProject: Gate::forUser($user)->allows('create', [Project::class, $team]),
            projectName: $project?->name,
            projectHref: $project === null ? null : ($production === null
                ? route('projects.show', [$project->id], absolute: false)
                : route('projects.canvas', [$project->id, $production->id], absolute: false)),
        );
    }
}
