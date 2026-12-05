<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\DeployHooks\CallDeployHook;
use App\Data\Api\DeployHookCallData;
use App\Exceptions\DomainRuleViolation;
use App\Http\Api\ApiOperation;
use App\Http\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\DeployHook;
use App\Support\PublicId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /api/v1/hooks/{hook}?token=…` (D124, docs/16 §1.5): a CMS or CI
 * deploys one service without a bearer token. An unknown hook and a wrong
 * secret answer the same 404, so the URL reveals nothing; the hash compare
 * is constant-time. Rate-limited per hook and per address.
 */
final class DeployHookCallController extends Controller
{
    #[ApiOperation(id: 'callDeployHook', summary: 'Call a deploy hook', tag: 'Deploy hooks', response: DeployHookCallData::class, status: 202, description: 'No bearer token: the hook\'s secret goes in `?token=` or the `X-Launchroom-Hook-Token` header. An unknown hook and a wrong secret both answer `404 not_found`; a service that can\'t be deployed yet answers `409 not_deployed`. 6 calls a minute per hook.')]
    public function __invoke(Request $request, string $hook, CallDeployHook $call): JsonResponse
    {
        $secret = $request->query('token', $request->header('X-Launchroom-Hook-Token'));
        $found = PublicId::isValid($hook, DeployHook::publicIdPrefix())
            ? DeployHook::query()->where('public_id', $hook)->first()
            : null;

        if (! $found instanceof DeployHook || ! is_string($secret) || ! $found->matches($secret)) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'No deploy hook with that address.']], 404);
        }

        try {
            $deployment = $call->handle($found, $request->ip());
        } catch (DomainRuleViolation $e) {
            return response()->json(['error' => ['code' => 'not_deployed', 'message' => $e->getMessage()]], 409);
        }

        return ApiResponse::item(new DeployHookCallData($deployment->public_id, $deployment->status), 202);
    }
}
