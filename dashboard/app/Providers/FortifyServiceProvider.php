<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Http\Auth\PasswordConfirmationThrottle;
use App\Http\Responses\UniformPasswordResetLinkResponse;
use App\Models\User;
use App\Support\Auth\OutgoingMail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use SensitiveParameter;

final class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One answer for every forgot-password request (docs/09 R10).
        $this->app->singleton(FailedPasswordResetLinkRequestResponse::class, UniformPasswordResetLinkResponse::class);
        $this->app->singleton(SuccessfulPasswordResetLinkRequestResponse::class, UniformPasswordResetLinkResponse::class);
    }

    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        // Fortify's confirm-password endpoint stays registered (unused since
        // D60): 5 failures/min per user and IP (review L4).
        Fortify::confirmPasswordsUsing(static function (User $user, #[SensitiveParameter] ?string $password): bool {
            PasswordConfirmationThrottle::confirm(request(), $user, $password);

            return true;
        });
    }

    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
            'mailConfigured' => OutgoingMail::configured(),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(5)->by($request->session()->get('login.id')));

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->string(Fortify::username())->toString()).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        // Revealing values: 10/min per user and 20/min per IP (review L4).
        RateLimiter::for('secret-reveal', function (Request $request): array {
            $user = $request->user()?->getAuthIdentifier();

            return [
                Limit::perMinute(10)->by('user:'.(is_scalar($user) ? (string) $user : (string) $request->ip())),
                Limit::perMinute(20)->by('ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('passkeys', fn (Request $request) => Limit::perMinute(10)->by(
            ($request->string('credential.id')->toString() ?: $request->session()->getId()).'|'.$request->ip(),
        ));
    }
}
