<?php

declare(strict_types=1);

namespace App\Http\Controllers\ApiTokens;

use App\Data\Api\ApiTeamOptionData;
use App\Data\Api\ApiTokenData;
use App\Enums\ApiTokenClient;
use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\User;
use App\Queries\Api\ApiTokenOptions;
use App\Services\OAuth\OAuthEndpoints;
use App\Support\InstallCommands;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * MCP in the sidebar (docs/16 §7.7): the MCP server's address, how each AI
 * app is told about it, and the viewer's connected apps. The page is at
 * `/mcp-server` because `/mcp` is the server itself.
 */
final class McpServerController extends Controller
{
    public function __invoke(#[CurrentUser] User $user, ApiTokenOptions $options, OAuthEndpoints $endpoints): Response
    {
        Gate::authorize('viewAny', ApiToken::class);

        $teams = $options->teams($user, ApiTokenClient::Mcp);

        return Inertia::render('mcp-server', [
            'mcpUrl' => $endpoints->mcpUrl(),
            'cliInstall' => InstallCommands::cli(),
            'team' => array_find($teams, static fn (ApiTeamOptionData $team): bool => $team->current) ?? $teams[0] ?? null,
            'apps' => array_values(array_filter(
                $options->tokens($user),
                static fn (ApiTokenData $token): bool => $token->client === ApiTokenClient::Mcp,
            )),
        ]);
    }
}
