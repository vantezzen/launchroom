<?php

declare(strict_types=1);

namespace App\Http\Controllers\ApiTokens;

use App\Actions\Api\ApproveCliLogin;
use App\Actions\Api\DenyCliLogin;
use App\Data\Api\ApproveCliLoginInput;
use App\Data\Api\CliLoginRequestData;
use App\Enums\ApiAbility;
use App\Enums\CliLoginStatus;
use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\CliLoginRequest;
use App\Models\User;
use App\Queries\Api\ApiTokenOptions;
use App\Support\Api\CliUserCode;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Sign in to the launchroom CLI?" (docs/16 §4). The person types the code
 * their terminal shows (RFC 8628 §5.4): a code that arrives with a link
 * proves nothing, since whoever sent the link started the sign-in. The
 * typed code is kept in the session, and only that request can be looked
 * at, approved or denied in it. They then pick the team, access and expiry.
 * Nothing in the link preselects more than the Deploy preset: Full access
 * and opt-in abilities the CLI asked for are only mentioned.
 */
final class CliLoginController extends Controller
{
    private const string SESSION_KEY = 'cli_login.code';

    /** Flashed after approving or denying, for the outcome page. */
    private const string ANSWERED_KEY = 'cli_login.answered';

    public function show(Request $request, #[CurrentUser] User $user, ApiTokenOptions $options): Response
    {
        Gate::authorize('viewAny', ApiToken::class);

        $code = $request->session()->get(self::SESSION_KEY) ?? $request->session()->get(self::ANSWERED_KEY);
        $login = is_string($code) ? $this->byCode($code) : null;

        if ($login instanceof CliLoginRequest) {
            Gate::authorize('view', $login);
        }

        // An answered or expired request is shown once; the next visit
        // (the next `launchroom login`) asks for a code again.
        if (! $login instanceof CliLoginRequest || $login->status !== CliLoginStatus::Pending || $login->isExpired()) {
            $request->session()->forget(self::SESSION_KEY);
        }

        [$suggested, $requested] = $this->requestedAbilities($request);

        return Inertia::render('cli/login', [
            'login' => $login instanceof CliLoginRequest ? new CliLoginRequestData(
                userCode: $login->user_code,
                status: $login->status,
                expired: $login->isExpired(),
                clientName: $login->client_name,
                hostname: $login->client_hostname,
                version: $login->client_version,
                ip: $login->ip,
                createdAt: $login->created_at->toIso8601String(),
                expiresAt: $login->expires_at->toIso8601String(),
                fromAnotherAddress: $login->ip !== null && $login->ip !== $request->ip(),
            ) : null,
            'teamOptions' => $options->teams($user),
            'suggestedAbilities' => $suggested,
            // Asked for by the CLI (`--abilities`, `--full-access`, D113) but
            // never preselected: the person picks them themselves.
            'requestedAbilities' => $requested,
            'requestedFullAccess' => $request->query('access') === 'full',
            'lifetimes' => ApiTokenOptions::lifetimes(),
            'defaultLifetime' => ApiTokenOptions::defaultLifetime(),
        ]);
    }

    /**
     * The code the person typed. Only an open request (or one this user
     * answered) is found; anything else is "no sign-in is waiting".
     */
    public function enter(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', ApiToken::class);

        $code = CliUserCode::normalize($request->string('code')->toString());
        $login = $code === null ? null : $this->byCode($code);

        if (! $login instanceof CliLoginRequest || Gate::denies('view', $login)) {
            throw ValidationException::withMessages(['code' => 'No sign-in is waiting for this code.']);
        }

        $request->session()->put(self::SESSION_KEY, $login->user_code);

        // What the CLI asked for travels on as a hint (never preselected beyond Deploy).
        $hints = array_filter([
            'access' => $request->input('access'),
            'abilities' => $request->input('abilities'),
        ], static fn (mixed $value): bool => is_string($value) && $value !== '');

        return to_route('cli-login.show', $hints);
    }

    public function approve(Request $request, string $code, ApproveCliLoginInput $input, #[CurrentUser] User $user, ApproveCliLogin $approve): RedirectResponse
    {
        $login = $this->entered($request, $code);
        Gate::authorize('answer', $login);

        $approve->handle($login, $user, $input, $this->auditActor($request, $user));

        return $this->answered($request, $login);
    }

    public function deny(Request $request, string $code, #[CurrentUser] User $user, DenyCliLogin $deny): RedirectResponse
    {
        $login = $this->entered($request, $code);
        Gate::authorize('answer', $login);

        $deny->handle($login, $user, $this->auditActor($request, $user));

        return $this->answered($request, $login);
    }

    /**
     * `launchroom login --abilities read,deploy,…` (docs/16 §7.6): only the
     * abilities of the Deploy preset are preselected; the others it asked
     * for (Run commands, secrets, data transfer, …) are listed for the
     * person to tick. The page offers only what their role allows.
     *
     * @return array{list<ApiAbility>, list<ApiAbility>} [preselected, only mentioned]
     */
    private function requestedAbilities(Request $request): array
    {
        $raw = mb_substr($request->string('abilities')->toString(), 0, 200);

        $asked = array_values(array_unique(array_filter(
            array_map(static fn (string $value): ?ApiAbility => ApiAbility::tryFrom(trim($value)), explode(',', $raw)),
        ), SORT_REGULAR));

        $defaults = ApiAbility::defaults();

        return [
            array_values(array_filter($asked, static fn (ApiAbility $ability): bool => in_array($ability, $defaults, true))),
            array_values(array_filter($asked, static fn (ApiAbility $ability): bool => ! in_array($ability, $defaults, true))),
        ];
    }

    private function answered(Request $request, CliLoginRequest $login): RedirectResponse
    {
        $request->session()->forget(self::SESSION_KEY);
        $request->session()->flash(self::ANSWERED_KEY, $login->user_code);

        return to_route('cli-login.show');
    }

    private function byCode(string $code): ?CliLoginRequest
    {
        return CliLoginRequest::query()->where('user_code', $code)->first();
    }

    /**
     * The request whose code this session typed in; any other code is 404.
     */
    private function entered(Request $request, string $code): CliLoginRequest
    {
        $normalized = CliUserCode::normalize($code);
        $login = $normalized === null || $request->session()->get(self::SESSION_KEY) !== $normalized ? null : $this->byCode($normalized);

        abort_unless($login instanceof CliLoginRequest, 404);

        return $login;
    }
}
