<?php

declare(strict_types=1);

namespace App\Http\Controllers\ApiTokens;

use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\User;
use App\Queries\Api\ApiTokenOptions;
use App\Queries\Api\DeployHooks;
use App\Queries\Api\RobotTokens;
use App\Support\InstallCommands;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Tokens & CLI (D124, docs/16 §1.3): one page for every way in
 * from outside the dashboard, by who uses it. For you: the CLI and your
 * personal tokens. For CI: the team's robot tokens and deploy hooks. AI
 * apps have their own page (McpServerController). Creating stays on each
 * card's own endpoint; this only reads.
 */
final class TokensController extends Controller
{
    public function __invoke(#[CurrentUser] User $user, ApiTokenOptions $options, RobotTokens $robots, DeployHooks $hooks): Response
    {
        Gate::authorize('viewAny', ApiToken::class);

        $team = $user->currentTeam;
        $ci = null;

        if ($team !== null && Gate::allows('viewRobotTokens', $team)) {
            $canManage = Gate::allows('manageRobotTokens', $team);
            $role = $user->roleIn($team);

            $ci = [
                'teamName' => $team->name,
                'robots' => $robots->forTeam($team),
                'hooks' => $hooks->forTeam($team),
                'canManage' => $canManage,
                'abilities' => $canManage && $role instanceof TeamRole ? ApiTokenOptions::abilities($role) : [],
                'scopes' => $canManage ? $robots->scopes($team) : [],
                'hookTargets' => $canManage ? $hooks->targets($team) : [],
            ];
        }

        return Inertia::render('settings/tokens', [
            'tokens' => $options->tokens($user),
            'teamOptions' => $options->teams($user),
            'lifetimes' => ApiTokenOptions::lifetimes(),
            'defaultLifetime' => ApiTokenOptions::defaultLifetime(),
            'apiUrl' => url('/api/v1'),
            'cliInstall' => InstallCommands::cli(),
            'ci' => $ci,
        ]);
    }
}
