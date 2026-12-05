<?php

declare(strict_types=1);

namespace App\Support\Variables;

/**
 * Settings most apps set before they go to production (mail, the app's name
 * and address, error reporting, allowed hosts), with a value that works for
 * most setups where there is one. Build settings group the unset ones as
 * "Common" and "Add the common ones" stages them (docs/06 §3.4, U20).
 */
final class CommonVariables
{
    /** Key → suggested value (null: the user fills it in). */
    private const array KEYS = [
        'APP_NAME' => null,
        'APP_URL' => null,
        'SITE_URL' => null,
        'BASE_URL' => null,
        'MAIL_MAILER' => 'smtp',
        'MAIL_HOST' => null,
        'MAIL_PORT' => '587',
        'MAIL_USERNAME' => null,
        'MAIL_PASSWORD' => null,
        'MAIL_FROM_ADDRESS' => null,
        'MAIL_FROM_NAME' => null,
        'SMTP_HOST' => null,
        'SMTP_PORT' => '587',
        'SMTP_USER' => null,
        'SMTP_USERNAME' => null,
        'SMTP_PASSWORD' => null,
        'SMTP_PASS' => null,
        'SMTP_FROM' => null,
        'EMAIL_HOST' => null,
        'EMAIL_PORT' => '587',
        'EMAIL_HOST_USER' => null,
        'EMAIL_HOST_PASSWORD' => null,
        'EMAIL_USE_TLS' => 'true',
        'EMAIL_FROM' => null,
        'DEFAULT_FROM_EMAIL' => null,
        'SENTRY_DSN' => null,
        'SENTRY_LARAVEL_DSN' => null,
        'ALLOWED_HOSTS' => null,
        'DJANGO_ALLOWED_HOSTS' => null,
        'CSRF_TRUSTED_ORIGINS' => null,
    ];

    public static function isCommon(string $key): bool
    {
        return array_key_exists($key, self::KEYS);
    }

    public static function suggestion(string $key): ?string
    {
        return self::KEYS[$key] ?? null;
    }

    /**
     * The common keys among `$keys`, in the curated order (mail settings
     * stay together).
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public static function among(array $keys): array
    {
        return array_values(array_filter(array_keys(self::KEYS), static fn (string $key): bool => in_array($key, $keys, true)));
    }
}
