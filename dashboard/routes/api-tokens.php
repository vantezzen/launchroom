<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\DeployHookCallController;
use App\Http\Controllers\ApiTokens\ApiDocsController;
use App\Http\Controllers\ApiTokens\ApiTokenController;
use App\Http\Controllers\ApiTokens\CliLoginController;
use App\Http\Controllers\ApiTokens\DeployHookController;
use App\Http\Controllers\ApiTokens\McpServerController;
use App\Http\Controllers\ApiTokens\RobotTokenController;
use App\Http\Controllers\ApiTokens\TokensController;
use Illuminate\Support\Facades\Route;

/*
| Settings → Tokens & CLI, the CLI sign-in approval page and the API reference
| (docs/16 §1.3, §2.4, §4). Registered from bootstrap/app.php; dashboard
| session pages (web group). Tokens are bound as `{apiToken}`: only the
| signed-in user's own (ApiServiceProvider).
*/

// A deploy hook is called from outside (a CMS, a CI): no session, no CSRF;
// the secret in the URL is the credential (D124).
Route::post('api/v1/hooks/{hook}', DeployHookCallController::class)
    ->where('hook', 'dhk_[0-9A-Za-z]{1,40}')
    ->middleware('throttle:deploy-hooks')
    ->name('deploy-hooks.call');

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    // Settings → Tokens & CLI (D124): one page for personal tokens, robot tokens and
    // deploy hooks. The old pages redirect to its cards.
    Route::get('settings/tokens', TokensController::class)->name('tokens');
    Route::permanentRedirect('settings/api-tokens', '/settings/tokens#you')->name('api-tokens.index');
    Route::post('settings/api-tokens', [ApiTokenController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('api-tokens.store');
    Route::delete('settings/api-tokens/{apiToken}', [ApiTokenController::class, 'destroy'])
        ->name('api-tokens.destroy');

    // MCP in the sidebar (docs/16 §7.7). `/mcp` itself is the MCP server.
    Route::get('mcp-server', McpServerController::class)->name('mcp-server');
    Route::permanentRedirect('settings/ai-agents', '/mcp-server')->name('ai-agents');

    // Settings → Tokens & CLI (For CI) (docs/16 §1.4): team-owned, `{robotToken}` binds the team's robot tokens only.
    Route::permanentRedirect('settings/robot-tokens', '/settings/tokens#ci')->name('robot-tokens.index');
    Route::post('settings/robot-tokens', [RobotTokenController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('robot-tokens.store');
    Route::post('settings/robot-tokens/{robotToken}/rotate', [RobotTokenController::class, 'rotate'])
        ->middleware('throttle:10,1')
        ->name('robot-tokens.rotate');
    Route::delete('settings/robot-tokens/{robotToken}', [RobotTokenController::class, 'destroy'])
        ->name('robot-tokens.destroy');

    // Deploy hooks (docs/16 §1.5): `{deployHook}` binds the hooks of the user's teams.
    Route::post('settings/deploy-hooks', [DeployHookController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('deploy-hooks.store');
    Route::delete('settings/deploy-hooks/{deployHook}', [DeployHookController::class, 'destroy'])
        ->name('deploy-hooks.destroy');

    Route::get('cli/login', [CliLoginController::class, 'show'])
        ->middleware('throttle:30,1')
        ->name('cli-login.show');
    // The person types the code from their terminal (docs/16 §4).
    Route::post('cli/login', [CliLoginController::class, 'enter'])
        ->middleware('throttle:10,1')
        ->name('cli-login.enter');
    Route::post('cli/login/{code}/approve', [CliLoginController::class, 'approve'])
        ->where('code', '[A-Za-z]{4}-?[A-Za-z]{4}')
        ->middleware('throttle:10,1')
        ->name('cli-login.approve');
    Route::post('cli/login/{code}/deny', [CliLoginController::class, 'deny'])
        ->where('code', '[A-Za-z]{4}-?[A-Za-z]{4}')
        ->middleware('throttle:10,1')
        ->name('cli-login.deny');

    Route::get('docs/api', ApiDocsController::class)->name('api-docs');
});
