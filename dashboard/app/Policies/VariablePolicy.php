<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\EnvironmentKind;
use App\Enums\Permission;
use App\Enums\VariableType;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Models\Variable;
use App\Services\Variables\ProductionSecretMarks;

final readonly class VariablePolicy
{
    public function __construct(
        private ProductionSecretMarks $production,
    ) {}

    public function view(User $user, Variable $variable): bool
    {
        return $user->hasTeamPermission($variable->team_id, Permission::View);
    }

    public function create(User $user, Project $project): bool
    {
        return $this->writeAny($user, $project->team_id);
    }

    /**
     * Whether the user may add or change variables in any of the team's
     * projects (the command palette's variable commands).
     */
    public function writeAny(User $user, Team|int $team): bool
    {
        return $user->hasTeamPermission($team, Permission::WriteVariables);
    }

    /**
     * With $type, the type it changes to ({@see retype()}).
     */
    public function update(User $user, Variable $variable, ?VariableType $type = null): bool
    {
        return ! $variable->isManagedByConnection()
            && $user->hasTeamPermission($variable->team_id, Permission::WriteVariables)
            && (! $type instanceof VariableType || $this->retype($user, $variable, $type));
    }

    /**
     * Turning a secret into config makes its value readable: only for members
     * who may reveal it anyway (docs/06 §3.1). Never without a user.
     */
    public function retype(?User $user, Variable $variable, VariableType $type): bool
    {
        if ($variable->type !== VariableType::Secret || $type !== VariableType::Config) {
            return true;
        }

        return $user instanceof User && $this->reveal($user, $variable);
    }

    public function delete(User $user, Variable $variable): bool
    {
        return ! $variable->isManagedByConnection()
            && $user->hasTeamPermission($variable->team_id, Permission::WriteVariables);
    }

    /**
     * Config values are readable by anyone who can see the service; secrets
     * need their own permission (docs/06 §3.1, docs/09 R9), and the one for
     * secrets outside production stops at values production uses or used (D182).
     */
    public function reveal(User $user, Variable $variable): bool
    {
        if ($variable->type !== VariableType::Secret) {
            return $user->hasTeamPermission($variable->team_id, Permission::View);
        }

        return $user->hasTeamPermission($variable->team_id, Permission::RevealSecrets)
            || ($user->hasTeamPermission($variable->team_id, Permission::RevealNonProductionSecrets) && $this->production->outsideProduction($variable));
    }

    /**
     * Every secret value of a project (resolved env export).
     */
    public function revealSecrets(User $user, Project $project): bool
    {
        return $user->hasTeamPermission($project->team_id, Permission::RevealSecrets);
    }

    /**
     * An environment's secret values, except those production uses or used:
     * the caller leaves them out (ExportEnvironment). Never production.
     */
    public function revealOutsideProduction(User $user, Environment $environment): bool
    {
        return $environment->kind !== EnvironmentKind::Production
            && $user->hasTeamPermission($environment->team_id, Permission::RevealNonProductionSecrets);
    }
}
