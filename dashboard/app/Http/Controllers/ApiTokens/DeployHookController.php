<?php

declare(strict_types=1);

namespace App\Http\Controllers\ApiTokens;

use App\Actions\DeployHooks\CreateDeployHook;
use App\Actions\DeployHooks\RevokeDeployHook;
use App\Data\Api\CreatedDeployHookData;
use App\Data\Api\CreateDeployHookInput;
use App\Data\Api\DeployHookData;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Toast;
use App\Models\DeployHook;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Tokens & CLI → Deploy hooks (D124, docs/16 §1.5): owners and admins
 * create (the URL in that JSON response only) and revoke them. A hook is a
 * team identity like a robot token, so the same permission guards it.
 */
final class DeployHookController extends Controller
{
    public function store(Request $request, CreateDeployHookInput $input, #[CurrentUser] User $user, CreateDeployHook $create): JsonResponse
    {
        $team = $user->currentTeam ?? throw new DomainRuleViolation('Pick a team first.');
        Gate::authorize('manageRobotTokens', $team);

        $new = $create->handle($user, $team, $input, $this->auditActor($request, $user));
        $hook = $new->hook->load(['serviceInstance.service', 'serviceInstance.environment.project', 'creator']);

        return response()
            ->json(new CreatedDeployHookData(DeployHookData::fromHook($hook), $new->url)->toArray(), 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function destroy(Request $request, DeployHook $deployHook, #[CurrentUser] User $user, RevokeDeployHook $revoke): RedirectResponse
    {
        Gate::authorize('manageRobotTokens', $deployHook->team);

        $revoke->handle($deployHook, $this->auditActor($request, $user));
        Toast::success("{$deployHook->name} revoked. Its URL stops working now.");

        return back();
    }
}
