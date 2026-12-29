<?php

declare(strict_types=1);

use App\Data\Canvas\CommonVariableData;
use App\Data\Canvas\DetectedPlanData;
use App\Data\Protocol\V1\BuildSummary;

/*
| Build's settings card (U20, D122): the settings a service's code reads and
| doesn't set are grouped (common ones, the rest without a fallback in code,
| the rest with one) instead of one warning each. A stock Laravel app reads
| dozens of them, nearly all with a default, and needs none before it runs.
*/

/** What config/*.php of a fresh Laravel app reads, and which have a default (env('X', …)). */
const LARAVEL_REFERENCES = [
    'APP_DEBUG', 'APP_ENV', 'APP_FAKER_LOCALE', 'APP_FALLBACK_LOCALE', 'APP_KEY', 'APP_LOCALE', 'APP_MAINTENANCE_DRIVER',
    'APP_MAINTENANCE_STORE', 'APP_NAME', 'APP_PREVIOUS_KEYS', 'APP_TIMEZONE', 'APP_URL', 'AUTH_GUARD', 'AUTH_MODEL',
    'AUTH_PASSWORD_BROKER', 'AUTH_PASSWORD_RESET_TOKEN_TABLE', 'AUTH_PASSWORD_TIMEOUT', 'AWS_ACCESS_KEY_ID',
    'AWS_BUCKET', 'AWS_DEFAULT_REGION', 'AWS_ENDPOINT', 'AWS_SECRET_ACCESS_KEY', 'AWS_URL', 'AWS_USE_PATH_STYLE_ENDPOINT',
    'BCRYPT_ROUNDS', 'CACHE_PREFIX', 'CACHE_STORE', 'DB_CACHE_CONNECTION', 'DB_CACHE_LOCK_CONNECTION', 'DB_CACHE_LOCK_TABLE',
    'DB_CACHE_TABLE', 'DB_CHARSET', 'DB_COLLATION', 'DB_CONNECTION', 'DB_DATABASE', 'DB_FOREIGN_KEYS', 'DB_HOST',
    'DB_PASSWORD', 'DB_PORT', 'DB_QUEUE', 'DB_QUEUE_CONNECTION', 'DB_QUEUE_RETRY_AFTER', 'DB_QUEUE_TABLE', 'DB_SOCKET',
    'DB_URL', 'DB_USERNAME', 'FILESYSTEM_DISK', 'LOG_CHANNEL', 'LOG_DAILY_DAYS', 'LOG_DEPRECATIONS_CHANNEL',
    'LOG_DEPRECATIONS_TRACE', 'LOG_LEVEL', 'LOG_PAPERTRAIL_HANDLER', 'LOG_SLACK_EMOJI', 'LOG_SLACK_USERNAME',
    'LOG_SLACK_WEBHOOK_URL', 'LOG_STACK', 'LOG_STDERR_FORMATTER', 'LOG_SYSLOG_FACILITY', 'MAIL_EHLO_DOMAIN',
    'MAIL_FROM_ADDRESS', 'MAIL_FROM_NAME', 'MAIL_HOST', 'MAIL_LOG_CHANNEL', 'MAIL_MAILER', 'MAIL_PASSWORD', 'MAIL_PORT',
    'MAIL_SCHEME', 'MAIL_URL', 'MAIL_USERNAME', 'MEMCACHED_HOST', 'MEMCACHED_PASSWORD', 'MEMCACHED_PERSISTENT_ID',
    'MEMCACHED_PORT', 'MEMCACHED_USERNAME', 'PAPERTRAIL_PORT', 'PAPERTRAIL_URL', 'POSTMARK_API_KEY', 'QUEUE_CONNECTION',
    'QUEUE_FAILED_DRIVER', 'REDIS_CACHE_CONNECTION', 'REDIS_CACHE_DB', 'REDIS_CLIENT', 'REDIS_CLUSTER', 'REDIS_DB',
    'REDIS_HOST', 'REDIS_PASSWORD', 'REDIS_PERSISTENT', 'REDIS_PORT', 'REDIS_PREFIX', 'REDIS_QUEUE',
    'REDIS_QUEUE_CONNECTION', 'REDIS_QUEUE_RETRY_AFTER', 'REDIS_URL', 'REDIS_USERNAME', 'RESEND_KEY', 'SESSION_CONNECTION',
    'SESSION_COOKIE', 'SESSION_DOMAIN', 'SESSION_DRIVER', 'SESSION_ENCRYPT', 'SESSION_EXPIRE_ON_CLOSE', 'SESSION_HTTP_ONLY',
    'SESSION_LIFETIME', 'SESSION_PARTITIONED_COOKIE', 'SESSION_PATH', 'SESSION_SAME_SITE', 'SESSION_SECURE_COOKIE',
    'SESSION_STORE', 'SESSION_TABLE', 'SLACK_BOT_USER_DEFAULT_CHANNEL', 'SLACK_BOT_USER_OAUTH_TOKEN', 'SQS_PREFIX',
    'SQS_QUEUE', 'SQS_SUFFIX',
];

const LARAVEL_WITHOUT_DEFAULT = [
    'APP_KEY', 'AWS_ACCESS_KEY_ID', 'AWS_BUCKET', 'AWS_ENDPOINT', 'AWS_SECRET_ACCESS_KEY', 'AWS_URL', 'DB_CACHE_CONNECTION',
    'DB_CACHE_LOCK_CONNECTION', 'DB_CACHE_LOCK_TABLE', 'DB_QUEUE_CONNECTION', 'DB_URL', 'LOG_STDERR_FORMATTER', 'MAIL_PASSWORD',
    'MAIL_SCHEME', 'MAIL_URL', 'MAIL_USERNAME', 'MEMCACHED_PASSWORD', 'MEMCACHED_PERSISTENT_ID', 'MEMCACHED_USERNAME',
    'PAPERTRAIL_PORT', 'PAPERTRAIL_URL', 'POSTMARK_API_KEY', 'REDIS_CACHE_CONNECTION', 'REDIS_QUEUE_CONNECTION',
    'REDIS_URL', 'REDIS_USERNAME', 'RESEND_KEY', 'SESSION_CONNECTION', 'SESSION_DOMAIN', 'SESSION_SECURE_COOKIE',
    'SESSION_STORE', 'SLACK_BOT_USER_DEFAULT_CHANNEL', 'SLACK_BOT_USER_OAUTH_TOKEN', 'SQS_SUFFIX',
];

/**
 * @param  array<string, mixed>  $extra
 */
function uvLaravel(array $extra = []): BuildSummary
{
    return BuildSummary::from([
        'builder' => 'railpack',
        'builderReason' => 'preset',
        'framework' => 'laravel',
        'envReferences' => LARAVEL_REFERENCES,
        'envDefaults' => array_values(array_diff(LARAVEL_REFERENCES, LARAVEL_WITHOUT_DEFAULT)),
        'generatedSecrets' => [['name' => 'APP_KEY', 'length' => 32, 'encoding' => 'base64']],
        'envAliases' => [['name' => 'APP_URL', 'from' => 'PUBLIC_URL']],
        ...$extra,
    ]);
}

test('a stock Laravel app needs nothing and most settings have a default', function (): void {
    $plan = DetectedPlanData::fromSummary(uvLaravel(), ['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD']);
    $unset = $plan->unsetVariables;

    expect($plan->missingSecrets)->toBe([])
        ->and($unset)->not->toBeNull()
        // Set by the service, generated (APP_KEY) or set per environment (APP_URL): not counted.
        ->and($unset?->total)->toBe(count(LARAVEL_REFERENCES) - 8)
        ->and($unset?->defaultsKnown)->toBeTrue()
        ->and($unset?->defaults)->toBeGreaterThan(intdiv($unset->total, 2))
        ->and(array_map(fn (CommonVariableData $common): string => $common->key, $unset->common))
        ->toBe(['APP_NAME', 'MAIL_MAILER', 'MAIL_HOST', 'MAIL_PORT', 'MAIL_USERNAME', 'MAIL_PASSWORD', 'MAIL_FROM_ADDRESS', 'MAIL_FROM_NAME'])
        ->and($unset->common[1]->value)->toBe('smtp')
        ->and($unset->common[1]->hasDefault)->toBeTrue()
        ->and($unset->common[4]->hasDefault)->toBeFalse()
        ->and($unset->withoutDefault)->toContain('AWS_ACCESS_KEY_ID')
        ->and($unset->withoutDefault)->not->toContain('APP_KEY')
        ->and($unset->withoutDefault)->not->toContain('MAIL_USERNAME')
        ->and($unset->withDefault)->toContain('SESSION_DRIVER')
        ->and(count($unset->common) + count($unset->withoutDefault) + count($unset->withDefault))->toBe($unset->total);
});

test('a Laravel app is told about SQLite only while no database is connected', function (): void {
    $summary = uvLaravel(['warnings' => [
        ['code' => 'sqlite-database', 'message' => 'This app uses SQLite.'],
        ['code' => 'file-sessions', 'message' => 'Sessions are files.'],
    ]]);

    // A new project's Databases section says it there.
    expect(DetectedPlanData::fromSummary($summary)->warnings)->toBe(['Sessions are files.'])
        ->and(DetectedPlanData::fromSummary($summary, ['DB_CONNECTION'])->sqliteWarning)->toBeNull()
        ->and(DetectedPlanData::fromSummary($summary, [])->sqliteWarning)->not->toBeNull();
});

test('plans from servers that do not report defaults count none as defaulted', function (): void {
    $unset = DetectedPlanData::fromSummary(uvLaravel(['envDefaults' => null]), [])->unsetVariables;

    expect($unset?->defaultsKnown)->toBeFalse()
        ->and($unset?->defaults)->toBe(0)
        ->and($unset?->withDefault)->toBe([])
        ->and($unset?->withoutDefault)->toContain('SESSION_DRIVER');
});

test('previews have no unset settings and the build tool default reads as default', function (): void {
    $summary = uvLaravel(['packages' => [['name' => 'php', 'version' => '8.4.1', 'source' => 'railpack default']]]);

    expect(DetectedPlanData::fromSummary($summary)->unsetVariables)->toBeNull()
        ->and(DetectedPlanData::fromSummary($summary, [])->runtimeSource)->toBe('default');
});
