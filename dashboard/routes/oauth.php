<?php

declare(strict_types=1);

use App\Http\Controllers\OAuth\AppSignInController;
use App\Http\Controllers\OAuth\OAuthClientController;
use App\Http\Controllers\OAuth\OAuthMetadataController;
use App\Http\Controllers\OAuth\OAuthTokenController;
use Illuminate\Support\Facades\Route;

/*
| Signing AI apps in to the MCP server at /mcp (docs/16 §7.7). `/mcp` itself
| never reaches PHP: FrankenPHP proxies it to the `mcp` service.
*/

// Called by the app, without a session (RouteFamily::OAuth).
Route::get('.well-known/oauth-protected-resource', [OAuthMetadataController::class, 'protectedResource'])->name('oauth.resource');
Route::get('.well-known/oauth-protected-resource/mcp', [OAuthMetadataController::class, 'protectedResource'])->name('oauth.resource.mcp');
Route::get('.well-known/oauth-authorization-server', [OAuthMetadataController::class, 'authorizationServer'])->name('oauth.server');
Route::post('oauth/register', OAuthClientController::class)->middleware('throttle:oauth-register')->name('oauth.register');
Route::post('oauth/token', [OAuthTokenController::class, 'store'])->middleware('throttle:oauth-token')->name('oauth.token');
Route::post('oauth/revoke', [OAuthTokenController::class, 'revoke'])->middleware('throttle:oauth-token')->name('oauth.revoke');

// The consent page.
Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('oauth/authorize', [AppSignInController::class, 'show'])->middleware('throttle:30,1')->name('oauth.authorize');
    Route::post('oauth/authorize', [AppSignInController::class, 'approve'])->middleware('throttle:10,1')->name('oauth.approve');
    Route::post('oauth/authorize/deny', [AppSignInController::class, 'deny'])->middleware('throttle:10,1')->name('oauth.deny');
});
