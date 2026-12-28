<?php

declare(strict_types=1);

namespace App\Support\Auth;

/**
 * Session key of the one-time line above the sign-in form, for something
 * that ended with being signed out (docs/09 R10). Toasts don't reach it.
 */
final class SignInNotice
{
    public const string KEY = 'auth.sign_in_notice';
}
