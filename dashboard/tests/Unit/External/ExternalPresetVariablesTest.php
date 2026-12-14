<?php

declare(strict_types=1);

use App\Data\Services\ExternalKey;
use App\Data\Services\ExternalSource;
use App\Enums\ConnectionStyle;
use App\Enums\VariableType;
use App\Exceptions\DomainRuleViolation;
use App\Support\External\ExternalPresetVariables;

/*
| What an external service holds per environment and what a connection
| injects (D159): the provider's canonical names plus framework aliases.
*/

function exPresets(): ExternalPresetVariables
{
    return resolve(ExternalPresetVariables::class);
}

/** @return array<string, string> */
function exValues(array $rows): array
{
    return array_map(static fn (array $row): string => $row[0], $rows);
}

test('Postmark holds its token, the from address and SMTP parts', function (): void {
    $rows = exPresets()->rows(new ExternalSource('postmark'), ['POSTMARK_API_TOKEN' => ' 1111-2222 ', 'MAIL_FROM_ADDRESS' => 'shop@example.com']);

    expect(exValues($rows))->toBe([
        'POSTMARK_API_TOKEN' => '1111-2222',
        'MAIL_FROM_ADDRESS' => 'shop@example.com',
        'SMTP_HOST' => 'smtp.postmarkapp.com',
        'SMTP_PORT' => '587',
        'SMTP_USERNAME' => '1111-2222',
        'SMTP_PASSWORD' => '1111-2222',
        'SMTP_SECURE' => 'false',
        'SMTP_URL' => 'smtp://1111-2222:1111-2222@smtp.postmarkapp.com:587',
        'EMAIL_URL' => 'smtp+tls://1111-2222:1111-2222@smtp.postmarkapp.com:587',
    ])
        ->and($rows['POSTMARK_API_TOKEN'][1])->toBe(VariableType::Secret)
        ->and($rows['SMTP_USERNAME'][1])->toBe(VariableType::Secret)
        ->and($rows['MAIL_FROM_ADDRESS'][1])->toBe(VariableType::Config);
});

test('each style injects the canonical names and the framework aliases', function (): void {
    $source = new ExternalSource('resend');

    expect(exPresets()->connectionVariables($source, ConnectionStyle::Api, 'mail'))->toBe([
        'RESEND_API_KEY' => '${{mail.RESEND_API_KEY}}',
        'AUTH_RESEND_KEY' => '${{mail.RESEND_API_KEY}}',
        'MAIL_FROM_ADDRESS' => '${{mail.MAIL_FROM_ADDRESS}}',
        'EMAIL_FROM' => '${{mail.MAIL_FROM_ADDRESS}}',
    ]);

    // Laravel 12 (RESEND_API_KEY) and 10/11 (RESEND_KEY), over SMTP by default.
    $laravel = exPresets()->connectionVariables($source, ConnectionStyle::Laravel, 'mail');
    expect($laravel['MAIL_MAILER'])->toBe('smtp')
        ->and($laravel['MAIL_URL'])->toBe('${{mail.SMTP_URL}}')
        ->and($laravel['RESEND_KEY'])->toBe('${{mail.RESEND_API_KEY}}')
        ->and($laravel['RESEND_API_KEY'])->toBe('${{mail.RESEND_API_KEY}}');

    $postmark = exPresets()->connectionVariables(new ExternalSource('postmark'), ConnectionStyle::Laravel, 'mail');
    expect($postmark['POSTMARK_TOKEN'])->toBe('${{mail.POSTMARK_API_TOKEN}}')
        ->and($postmark['POSTMARK_API_KEY'])->toBe('${{mail.POSTMARK_API_TOKEN}}');

    // Django (django-environ), Auth.js and Nodemailer.
    $smtp = exPresets()->connectionVariables($source, ConnectionStyle::Smtp, 'mail');
    expect($smtp['EMAIL_URL'])->toBe('${{mail.EMAIL_URL}}')
        ->and($smtp['EMAIL_SERVER'])->toBe('${{mail.SMTP_URL}}')
        ->and($smtp['DEFAULT_FROM_EMAIL'])->toBe('${{mail.MAIL_FROM_ADDRESS}}');

    // A style a preset doesn't offer injects nothing.
    expect(exPresets()->connectionVariables(new ExternalSource('smtp'), ConnectionStyle::Api, 'mail'))->toBe([]);
});

test('every name a style injects references a row the service holds', function (string $preset, array $fields): void {
    $source = new ExternalSource($preset);
    $rows = exPresets()->rows($source, $fields);

    foreach (ExternalPresetVariables::styles($source) as $style) {
        foreach (exPresets()->connectionVariables($source, $style, 'ext') as $value) {
            preg_match_all('/\$\{\{ext\.([A-Z0-9_]+)\}\}/', $value, $m);

            foreach ($m[1] as $key) {
                expect($rows)->toHaveKey($key);
            }
        }
    }
})->with([
    'postmark' => ['postmark', ['POSTMARK_API_TOKEN' => 't', 'MAIL_FROM_ADDRESS' => 'a@example.com']],
    'resend' => ['resend', ['RESEND_API_KEY' => 're_x', 'MAIL_FROM_ADDRESS' => 'a@example.com']],
    'ses' => ['ses', ['AWS_REGION' => 'eu-west-1', 'AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE123456', 'AWS_SECRET_ACCESS_KEY' => 's', 'MAIL_FROM_ADDRESS' => 'a@example.com']],
    'smtp' => ['smtp', ['SMTP_HOST' => 'smtp.example.com', 'SMTP_PORT' => '465', 'SMTP_USERNAME' => 'u', 'SMTP_PASSWORD' => 'p@ss:w/rd', 'MAIL_FROM_ADDRESS' => 'a@example.com']],
    'postgres' => ['postgres', ['DATABASE_URL' => 'postgres://u:p@db.example.com:6543/app']],
    'mysql' => ['mysql', ['DATABASE_URL' => 'mysql://u:p@db.example.com/app']],
    'mongodb' => ['mongodb', ['MONGO_URL' => 'mongodb+srv://u:p@cluster0.example.net/app']],
    'redis' => ['redis', ['REDIS_URL' => 'rediss://default:p@redis.example.com:6380']],
]);

test('SMTP URLs encode the credentials and follow the port', function (): void {
    $rows = exValues(exPresets()->rows(new ExternalSource('smtp'), [
        'SMTP_HOST' => 'SMTP.Example.com', 'SMTP_PORT' => '465', 'SMTP_USERNAME' => 'me@example.com', 'SMTP_PASSWORD' => 'p@ss:w/rd', 'MAIL_FROM_ADDRESS' => 'me@example.com',
    ]));

    expect($rows['SMTP_URL'])->toBe('smtps://me%40example.com:p%40ss%3Aw%2Frd@smtp.example.com:465')
        ->and($rows['EMAIL_URL'])->toBe('smtp+ssl://me%40example.com:p%40ss%3Aw%2Frd@smtp.example.com:465')
        ->and($rows['SMTP_SECURE'])->toBe('true');
});

test('Amazon SES gets its SMTP password from the secret key (AWS’s conversion)', function (): void {
    // Computed with AWS's documented script for this example key.
    expect(ExternalPresetVariables::sesSmtpPassword('wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1'))->toBe('BLBM/9hSUELfq8Gw+rU1YcBjkOxGbhT2XG763xVLGWL9');

    $rows = exValues(exPresets()->rows(new ExternalSource('ses'), [
        'AWS_REGION' => 'us-east-1', 'AWS_ACCESS_KEY_ID' => 'AKIAIOSFODNN7EXAMPLE', 'AWS_SECRET_ACCESS_KEY' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'MAIL_FROM_ADDRESS' => 'a@example.com',
    ]));

    expect($rows['SMTP_HOST'])->toBe('email-smtp.us-east-1.amazonaws.com')
        ->and($rows['SMTP_URL'])->toBe('smtp://AKIAIOSFODNN7EXAMPLE:BLBM%2F9hSUELfq8Gw%2BrU1YcBjkOxGbhT2XG763xVLGWL9@email-smtp.us-east-1.amazonaws.com:587');
});

test('a database URL fills the engine’s own names', function (): void {
    $rows = exValues(exPresets()->rows(new ExternalSource('mysql'), ['DATABASE_URL' => 'mysql://app%40x:s%3Acret@db.example.com/shop']));

    expect($rows)->toMatchArray([
        'DATABASE_URL' => 'mysql://app%40x:s%3Acret@db.example.com/shop',
        'MYSQLHOST' => 'db.example.com',
        'MYSQLPORT' => '3306',
        'MYSQL_USER' => 'app@x',
        'MYSQL_PASSWORD' => 's:cret',
        'MYSQL_DATABASE' => 'shop',
    ])->and(ExternalPresetVariables::host(new ExternalSource('mysql'), $rows))->toBe('db.example.com');
});

test('fields are checked and name the field to fix', function (string $preset, array $fields, string $field): void {
    $refusal = null;

    try {
        exPresets()->rows(new ExternalSource($preset), $fields);
    } catch (DomainRuleViolation $e) {
        $refusal = $e;
    }

    expect($refusal?->field)->toBe($field);
})->with([
    'missing token' => ['postmark', ['MAIL_FROM_ADDRESS' => 'a@example.com'], 'POSTMARK_API_TOKEN'],
    'bad from' => ['resend', ['RESEND_API_KEY' => 're_x', 'MAIL_FROM_ADDRESS' => 'nope'], 'MAIL_FROM_ADDRESS'],
    'a reference' => ['resend', ['RESEND_API_KEY' => '${{shared.X}}', 'MAIL_FROM_ADDRESS' => 'a@example.com'], 'RESEND_API_KEY'],
    'bad port' => ['smtp', ['SMTP_HOST' => 'smtp.example.com', 'SMTP_PORT' => '99999', 'MAIL_FROM_ADDRESS' => 'a@example.com'], 'SMTP_PORT'],
    'wrong scheme' => ['postgres', ['DATABASE_URL' => 'mysql://u:p@db.example.com/app'], 'DATABASE_URL'],
    'bad region' => ['ses', ['AWS_REGION' => 'mars', 'AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE123456', 'AWS_SECRET_ACCESS_KEY' => 's', 'MAIL_FROM_ADDRESS' => 'a@example.com'], 'AWS_REGION'],
]);

test('key/values hold their keys as written', function (): void {
    $source = new ExternalSource('values', [new ExternalKey('STRIPE_SECRET_KEY'), new ExternalKey('STRIPE_PUBLISHABLE_KEY', false)]);
    $rows = exPresets()->rows($source, ['STRIPE_SECRET_KEY' => 'sk_live_x', 'STRIPE_PUBLISHABLE_KEY' => 'pk_live_y']);

    expect($rows)->toBe(['STRIPE_SECRET_KEY' => ['sk_live_x', VariableType::Secret], 'STRIPE_PUBLISHABLE_KEY' => ['pk_live_y', VariableType::Config]])
        ->and(exPresets()->connectionVariables($source, ConnectionStyle::Api, 'stripe'))->toBe(['STRIPE_SECRET_KEY' => '${{stripe.STRIPE_SECRET_KEY}}', 'STRIPE_PUBLISHABLE_KEY' => '${{stripe.STRIPE_PUBLISHABLE_KEY}}']);
});
