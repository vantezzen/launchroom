<?php

declare(strict_types=1);

use App\Support\External\ExternalMatch;
use App\Support\External\ExternalMatcher;

/*
| D162: the matcher finds outside services in one app's variables. Pure:
| a table of variable sets and what it finds, true and false positives.
*/

/**
 * @param  array<string, string|null>  $variables
 * @return array<string, ExternalMatch> by preset id
 */
function exMatch(array $variables): array
{
    $out = [];

    foreach (ExternalMatcher::match($variables) as $match) {
        $out[$match->preset->id] = $match;
    }

    return $out;
}

test('finds providers by name, value or host', function (array $variables, string $preset, array $refs): void {
    $matches = exMatch($variables);

    expect($matches)->toHaveKey($preset)
        ->and($matches[$preset]->refs)->toEqualCanonicalizing($refs)
        ->and($matches[$preset]->complete())->toBeTrue();
})->with([
    'stripe by name, Cashier names too' => [
        ['STRIPE_SECRET' => 'sk_live_'.str_repeat('a', 24), 'STRIPE_KEY' => 'pk_live_x', 'APP_NAME' => 'shop'],
        'stripe', ['STRIPE_SECRET' => 'STRIPE_SECRET_KEY', 'STRIPE_KEY' => 'STRIPE_PUBLISHABLE_KEY'],
    ],
    'stripe by value under an unknown name' => [
        ['PAYMENTS_TOKEN' => 'sk_test_'.str_repeat('b', 30)],
        'stripe', ['PAYMENTS_TOKEN' => 'STRIPE_SECRET_KEY'],
    ],
    'openai by project key prefix' => [
        ['LLM_KEY' => 'sk-proj-'.str_repeat('c', 40)],
        'openai', ['LLM_KEY' => 'OPENAI_API_KEY'],
    ],
    'anthropic by name' => [['ANTHROPIC_API_KEY' => 'sk-ant-api03-xyz'], 'anthropic', ['ANTHROPIC_API_KEY' => 'ANTHROPIC_API_KEY']],
    'sentry by DSN host' => [
        ['ERROR_REPORTING' => 'https://abc@o12.ingest.us.sentry.io/345'],
        'sentry', ['ERROR_REPORTING' => 'SENTRY_DSN'],
    ],
    'neon by database host' => [
        ['DATABASE_URL' => 'postgresql://u:p@ep-cool-1.eu-central-1.aws.neon.tech/app?sslmode=require'],
        'neon', ['DATABASE_URL' => 'DATABASE_URL'],
    ],
    'a generic postgres at a public host' => [
        ['DATABASE_URL' => 'postgres://u:p@db.example.com:5432/app'],
        'postgres', ['DATABASE_URL' => 'DATABASE_URL'],
    ],
    'postmark with a Laravel from address' => [
        ['POSTMARK_TOKEN' => 't-1', 'MAIL_FROM_ADDRESS' => 'shop@example.com'],
        'postmark', ['POSTMARK_TOKEN' => 'POSTMARK_API_TOKEN', 'MAIL_FROM_ADDRESS' => 'MAIL_FROM_ADDRESS'],
    ],
    'sendgrid by its SMTP host, the password is the key' => [
        ['MAIL_HOST' => 'smtp.sendgrid.net', 'MAIL_PORT' => '587', 'MAIL_USERNAME' => 'apikey', 'MAIL_PASSWORD' => 'SG.x', 'MAIL_FROM_ADDRESS' => 'a@example.com'],
        'sendgrid', ['MAIL_FROM_ADDRESS' => 'MAIL_FROM_ADDRESS', 'MAIL_HOST' => 'SMTP_HOST', 'MAIL_PORT' => 'SMTP_PORT', 'MAIL_USERNAME' => 'SMTP_USERNAME', 'MAIL_PASSWORD' => 'SMTP_PASSWORD'],
    ],
    'a generic SMTP server' => [
        ['SMTP_HOST' => 'mail.example.org', 'SMTP_PORT' => '465', 'SMTP_USERNAME' => 'u', 'SMTP_PASSWORD' => 'p', 'EMAIL_FROM' => 'a@example.org'],
        'smtp', ['SMTP_HOST' => 'SMTP_HOST', 'SMTP_PORT' => 'SMTP_PORT', 'SMTP_USERNAME' => 'SMTP_USERNAME', 'SMTP_PASSWORD' => 'SMTP_PASSWORD', 'EMAIL_FROM' => 'MAIL_FROM_ADDRESS'],
    ],
]);

test('stays quiet where nothing is outside', function (array $variables): void {
    expect(ExternalMatcher::match($variables))->toBe([]);
})->with([
    'plain app settings' => [['APP_NAME' => 'shop', 'APP_ENV' => 'production', 'LOG_LEVEL' => 'info', 'SECRET_KEY' => 'abc']],
    'a database on the private network' => [['DATABASE_URL' => 'postgres://u:p@postgres:5432/app', 'REDIS_URL' => 'redis://redis.internal:6379']],
    'a loopback database' => [['DATABASE_URL' => 'postgres://u:p@127.0.0.1/app']],
    'a local mail catcher' => [['MAIL_HOST' => 'mailpit', 'MAIL_PORT' => '1025']],
    'a generic API key' => [['API_KEY' => 'sk-'.str_repeat('d', 48)]],
    'AWS keys (S3 as much as SES)' => [['AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE123456', 'AWS_SECRET_ACCESS_KEY' => 's', 'AWS_REGION' => 'eu-west-1']],
    'a Google key (Maps or Firebase as much as Gemini)' => [['GOOGLE_API_KEY' => 'AIza'.str_repeat('e', 35)]],
    'a JDBC URL' => [['DB_URL' => 'jdbc:postgresql://db.example.com/app']],
    'a URL that only looks like a host' => [['HOMEPAGE' => 'https://neon.tech.example.com/']],
]);

test('names decide where key prefixes collide', function (): void {
    $matches = exMatch(['CLERK_SECRET_KEY' => 'sk_live_'.str_repeat('f', 30), 'CLERK_PUBLISHABLE_KEY' => 'pk_live_x']);

    expect(array_keys($matches))->toBe(['clerk'])
        ->and($matches['clerk']->refs)->toHaveKey('CLERK_SECRET_KEY');
});

test('the canonical key wins over an alias for the value', function (): void {
    $match = exMatch(['STRIPE_SECRET' => 'sk_live_old'.str_repeat('a', 20), 'STRIPE_SECRET_KEY' => 'sk_live_new'.str_repeat('a', 20)])['stripe'];

    expect($match->fields['STRIPE_SECRET_KEY'])->toStartWith('sk_live_new')
        ->and($match->refs)->toBe(['STRIPE_SECRET_KEY' => 'STRIPE_SECRET_KEY', 'STRIPE_SECRET' => 'STRIPE_SECRET_KEY']);
});

test('a provider without a required value is incomplete', function (): void {
    $match = exMatch(['RESEND_API_KEY' => 're_'.str_repeat('x', 24)])['resend'];

    expect($match->complete())->toBeFalse()
        ->and($match->missing)->toBe(['MAIL_FROM_ADDRESS']);
});

test('two database URLs at two endpoints are two matches; the same URL twice is one', function (): void {
    $pooled = 'postgresql://u:p@ep-1-pooler.eu.aws.neon.tech/app';
    $matches = ExternalMatcher::match(['DATABASE_URL' => $pooled, 'POSTGRES_PRISMA_URL' => $pooled, 'DIRECT_URL' => 'postgresql://u:p@ep-1.eu.aws.neon.tech/app']);

    expect($matches)->toHaveCount(2)
        ->and(array_keys($matches[0]->refs))->toBe(['DATABASE_URL', 'POSTGRES_PRISMA_URL']);
});

test('names alone (a .env.example) find providers but no databases', function (): void {
    $matches = exMatch(['STRIPE_SECRET_KEY' => null, 'SENTRY_DSN' => null, 'DATABASE_URL' => null, 'APP_KEY' => null]);

    expect(array_keys($matches))->toEqualCanonicalizing(['stripe', 'sentry'])
        ->and($matches['stripe']->complete())->toBeTrue();
});

test('a match never prints its values', function (): void {
    $match = exMatch(['STRIPE_SECRET_KEY' => 'sk_live_'.str_repeat('z', 30)])['stripe'];

    expect(print_r($match, true))->not->toContain('sk_live_');
});

test('a self-hosted DSN is found once, as Sentry; GlitchTip is picked by hand (D183)', function (): void {
    $matches = exMatch(['SENTRY_DSN' => 'https://0123456789abcdef0123456789abcdef@errors.example.com/1', 'SENTRY_AUTH_TOKEN' => 'sntrys_'.str_repeat('a', 20)]);

    expect(array_keys($matches))->toBe(['sentry'])
        ->and($matches['sentry']->complete())->toBeTrue();
});
