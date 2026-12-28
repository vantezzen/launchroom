<?php

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Actions\OAuth\ApproveAppSignIn;
use App\Actions\OAuth\DenyAppSignIn;
use App\Data\Api\ApproveSignInInput;
use App\Data\OAuth\AppSignInData;
use App\Enums\ApiTokenClient;
use App\Exceptions\OAuthError;
use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\User;
use App\Queries\Api\ApiTokenOptions;
use App\Services\OAuth\AuthorizationRequests;
use App\Services\OAuth\OAuthEndpoints;
use App\Support\OAuth\AuthorizationRequest;
use App\Support\OAuth\RedirectUri;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Connect Claude to launchroom?" (docs/16 §7.7): the OAuth authorization
 * endpoint. The answer is posted to the same URL, so the request is checked
 * again from its own query and nothing is kept in between. Only the Deploy
 * preset is ever preselected, whatever the app asked for.
 */
final class AppSignInController extends Controller
{
    public function __construct(
        private readonly AuthorizationRequests $requests,
        private readonly OAuthEndpoints $endpoints,
    ) {}

    public function show(Request $request, #[CurrentUser] User $user, ApiTokenOptions $options): Response
    {
        Gate::authorize('viewAny', ApiToken::class);

        try {
            $signIn = $this->requests->read($request->query());
        } catch (OAuthError $error) {
            return $this->refused($request, $error);
        }

        return Inertia::render('oauth/authorize', [
            'app' => AppSignInData::for($signIn),
            'problem' => null,
            'teamOptions' => $options->teams($user, ApiTokenClient::Mcp),
            'lifetimes' => ApiTokenOptions::lifetimes(),
            'defaultLifetime' => ApiTokenOptions::defaultLifetime(),
        ])->toResponse($request);
    }

    public function approve(Request $request, ApproveSignInInput $input, #[CurrentUser] User $user, ApproveAppSignIn $approve): Response
    {
        Gate::authorize('viewAny', ApiToken::class);

        try {
            $signIn = $this->requests->read($request->query());
        } catch (OAuthError $error) {
            return $this->refused($request, $error);
        }

        return $this->answer($signIn, ['code' => $approve->handle($signIn, $user, $input, $this->auditActor($request, $user))]);
    }

    public function deny(Request $request, #[CurrentUser] User $user, DenyAppSignIn $deny): Response
    {
        Gate::authorize('viewAny', ApiToken::class);

        try {
            $signIn = $this->requests->read($request->query());
        } catch (OAuthError $error) {
            return $this->refused($request, $error);
        }

        $deny->handle($signIn, $user, $this->auditActor($request, $user));

        return $this->answer($signIn, ['error' => 'access_denied', 'error_description' => 'The person denied access.']);
    }

    /**
     * @param  array<string, string>  $params
     */
    private function answer(AuthorizationRequest $signIn, array $params): Response
    {
        return $this->sendTo($signIn->redirectUri, $signIn->state, $params);
    }

    /**
     * An unknown app or redirect URI is explained here: sending the person
     * on would make launchroom an open redirector.
     */
    private function refused(Request $request, OAuthError $error): Response
    {
        if ($error->redirectUri !== null) {
            return $this->sendTo($error->redirectUri, $error->state, ['error' => $error->errorCode, 'error_description' => $error->getMessage()]);
        }

        return Inertia::render('oauth/authorize', ['app' => null, 'problem' => $error->getMessage(), 'teamOptions' => [], 'lifetimes' => [], 'defaultLifetime' => 0])
            ->toResponse($request)
            ->setStatusCode(400);
    }

    /**
     * With `iss` (RFC 9207), so an app that talks to several servers can't
     * be tricked into sending this code to another one.
     *
     * @param  array<string, string>  $params
     */
    private function sendTo(string $redirectUri, ?string $state, array $params): Response
    {
        return Inertia::location(RedirectUri::with($redirectUri, [
            ...$params,
            ...($state === null ? [] : ['state' => $state]),
            'iss' => $this->endpoints->issuer(),
        ]));
    }
}
