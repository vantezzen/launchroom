<?php

declare(strict_types=1);

namespace App\Http\Controllers\ApiTokens;

use App\Actions\Api\CreateRobotToken;
use App\Actions\Api\RevokeRobotToken;
use App\Actions\Api\RotateRobotToken;
use App\Data\Api\CreatedRobotTokenData;
use App\Data\Api\CreateRobotTokenInput;
use App\Data\Api\RobotTokenData;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Toast;
use App\Models\ApiToken;
use App\Models\Team;
use App\Models\User;
use App\Support\Api\NewApiToken;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;

/**
 * Settings → Tokens & CLI (For CI) (docs/16 §1.4): the current team's robots; owners
 * and admins create, rotate (the plaintext in that JSON response only) and
 * revoke them.
 */
final class RobotTokenController extends Controller
{
    public function store(Request $request, CreateRobotTokenInput $input, #[CurrentUser] User $user, CreateRobotToken $create): JsonResponse
    {
        $team = $this->team($user);
        Gate::authorize('manageRobotTokens', $team);

        return $this->created($create->handle($user, $team, $input, $this->auditActor($request, $user)));
    }

    public function rotate(Request $request, ApiToken $robotToken, #[CurrentUser] User $user, RotateRobotToken $rotate): JsonResponse
    {
        Gate::authorize('manageRobotTokens', $robotToken->team);

        return $this->created($rotate->handle($robotToken, $this->auditActor($request, $user)));
    }

    public function destroy(Request $request, ApiToken $robotToken, #[CurrentUser] User $user, RevokeRobotToken $revoke): RedirectResponse
    {
        Gate::authorize('manageRobotTokens', $robotToken->team);

        $revoke->handle($robotToken, $this->auditActor($request, $user));
        Toast::success("{$robotToken->name} revoked. Requests that use it are refused from now on.");

        return back();
    }

    private function team(User $user): Team
    {
        return $user->currentTeam ?? throw new DomainRuleViolation('Pick a team first.');
    }

    private function created(NewApiToken $new): JsonResponse
    {
        $token = $new->token->load(['project', 'service', 'user.robotCreator:id,name']);

        return response()
            ->json(new CreatedRobotTokenData(RobotTokenData::fromToken($token, $token->user), $new->plainText)->toArray(), 201)
            ->header('Cache-Control', 'no-store, private');
    }
}
