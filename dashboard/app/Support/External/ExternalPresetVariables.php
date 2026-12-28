<?php

declare(strict_types=1);

namespace App\Support\External;

use App\Data\External\ExternalChoiceData;
use App\Data\External\ExternalFieldData;
use App\Data\Services\ExternalKey;
use App\Data\Services\ExternalSource;
use App\Drivers\DatabaseEngines\ConnectionPart;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\ConnectionStyle;
use App\Enums\DatabaseEngine;
use App\Enums\External\ExternalPresetKind;
use App\Enums\VariableType;
use App\Exceptions\DomainRuleViolation;
use LogicException;
use SensitiveParameter;

/**
 * The variables of an external service (D159), per preset: the fields
 * people fill, the rows the service holds in an environment (the fields
 * plus what follows from them, like SMTP parts or a URL's host), and what
 * a connection injects in each style. Connections only reference the
 * service's own rows (`${{mail.SMTP_PASSWORD}}`), so they stay
 * environment-relative like every connection.
 *
 * Email presets all hold the same SMTP rows, so a connection's SMTP and
 * Laravel styles work for every provider. Database presets hold the rows a
 * managed database of that engine holds, so a connection uses the engine's
 * own styles unchanged.
 */
final readonly class ExternalPresetVariables
{
    /** SMTP rows every email preset holds. */
    public const array SMTP_KEYS = ['SMTP_HOST', 'SMTP_PORT', 'SMTP_USERNAME', 'SMTP_PASSWORD', 'SMTP_SECURE', 'SMTP_URL', 'EMAIL_URL'];

    public const string FROM = 'MAIL_FROM_ADDRESS';

    public function __construct(
        private DatabaseEngines $engines,
    ) {}

    /**
     * @return list<ExternalFieldData>
     */
    public static function fields(ExternalSource $source): array
    {
        $preset = $source->definition();

        return match ($preset->kind) {
            ExternalPresetKind::Values => array_map(
                static fn (ExternalKey $key): ExternalFieldData => new ExternalFieldData($key->key, $key->key, $key->secret, true),
                $source->keys,
            ),
            ExternalPresetKind::Database => [new ExternalFieldData($preset->urlKey(), 'Connection URL', true, true, $preset->urlPlaceholder, $preset->urlHint)],
            default => [
                ...array_map(static fn (ExternalVariableSpec $variable): ExternalFieldData => new ExternalFieldData(
                    $variable->key,
                    $variable->label,
                    $variable->secret,
                    $variable->required,
                    $variable->placeholder,
                    $variable->hint,
                    array_map(static fn (string $value, string $label): ExternalChoiceData => new ExternalChoiceData($value, $label), array_keys($variable->choices), $variable->choices),
                ), $preset->variables),
                ...($preset->sendsEmail() ? [new ExternalFieldData(self::FROM, 'From address', false, true, 'hello@example.com', 'The sender your apps use. The provider must allow it.')] : []),
            ],
        };
    }

    /**
     * The rows the service holds in one environment for these field values.
     * Validates the fields; errors name the field's key.
     *
     * @param  array<string, string>  $values  field key => value
     * @param  list<string>  $secret  fields and rows that hold a secret, whatever the preset says
     * @return array<string, array{string, VariableType}> key => value and type
     *
     * @throws DomainRuleViolation
     */
    public function rows(ExternalSource $source, #[SensitiveParameter] array $values, array $secret = []): array
    {
        $fields = self::fields($source);
        $clean = [];

        foreach ($fields as $field) {
            $value = trim($values[$field->key] ?? '');

            if ($field->required && $value === '') {
                throw DomainRuleViolation::on($field->key, "Enter the {$this->lower($field->label)}.");
            }

            if (strlen($value) > 4096 || str_contains($value, "\0") || preg_match('/[\r\n]/', $value) === 1) {
                throw DomainRuleViolation::on($field->key, "The {$this->lower($field->label)} is too long or spans lines.");
            }

            // Values are stored as variables, where ${{ … }} is a reference.
            if (str_contains($value, '${{')) {
                throw DomainRuleViolation::on($field->key, "The {$this->lower($field->label)} can’t contain \${{.");
            }

            if ($field->choices !== [] && $value !== '' && ! in_array($value, array_map(static fn (ExternalChoiceData $choice): string => $choice->value, $field->choices), true)) {
                throw DomainRuleViolation::on($field->key, "Pick one of the offered values for the {$this->lower($field->label)}.");
            }

            $spec = $source->definition()->variable($field->key);

            if ($spec?->pattern !== null && $value !== '' && preg_match('~'.$spec->pattern.'~', $value) !== 1) {
                throw DomainRuleViolation::on($field->key, $spec->patternMessage ?? "The {$this->lower($field->label)} doesn’t look right.");
            }

            $clean[$field->key] = $value;
        }

        $preset = $source->definition();

        $rows = match (true) {
            $preset->sendsEmail() => $this->email($preset, $clean),
            $preset->engine() instanceof DatabaseEngine => $this->database($preset, $clean[$preset->urlKey()]),
            default => array_combine(array_keys($clean), array_map(
                static fn (ExternalFieldData $field): array => [$clean[$field->key], $field->secret ? VariableType::Secret : VariableType::Config],
                $fields,
            )),
        };

        return $this->keepSecret($rows, array_intersect_key($clean, array_flip($secret)), $secret);
    }

    /**
     * Whether the SMTP host is one the preset names itself, so a login only
     * ever reaches the provider.
     */
    public static function isOwnHost(ExternalSource $source, string $host): bool
    {
        $preset = $source->definition();
        $template = $preset->smtp->host ?? '';
        $variable = ExternalSmtpTemplate::variableOf($template);

        return $variable === null
            ? $preset->smtp?->isSes() === true || $host === $template
            : in_array($host, array_map(strval(...), array_keys($preset->variable($variable)->choices ?? [])), true);
    }

    /**
     * A row of these names, or with one of these values in it, is a secret.
     *
     * @param  array<string, array{string, VariableType}>  $rows
     * @param  array<string, string>  $values
     * @param  list<string>  $keys
     * @return array<string, array{string, VariableType}>
     */
    private function keepSecret(array $rows, #[SensitiveParameter] array $values, array $keys): array
    {
        $values = array_filter($values, static fn (string $value): bool => $value !== '');

        foreach ($rows as $key => [$value]) {
            if (in_array($key, $keys, true) || array_any($values, static fn (string $secret): bool => stripos($value, $secret) !== false || stripos($value, rawurlencode($secret)) !== false)) {
                $rows[$key][1] = VariableType::Secret;
            }
        }

        return $rows;
    }

    /**
     * Where the values point, for the node's line ("At db.example.com"):
     * the host of an SMTP server or database; null for providers.
     *
     * @param  array<string, string>  $rows  key => value
     */
    public static function host(ExternalSource $source, #[SensitiveParameter] array $rows): ?string
    {
        $preset = $source->definition();

        if ($preset->isProvider() || $preset->isValues()) {
            return null;
        }

        $host = $preset->sendsEmail() ? ($rows['SMTP_HOST'] ?? null) : null;

        foreach (['PGHOST', 'MYSQLHOST', 'MONGOHOST', 'REDIS_HOST'] as $key) {
            $host ??= $rows[$key] ?? null;
        }

        return $host === null || $host === '' ? null : strtolower(substr($host, 0, 253));
    }

    /**
     * The styles a connection to this service offers, the default first.
     *
     * @return list<ConnectionStyle>
     */
    public static function styles(ExternalSource $source): array
    {
        $preset = $source->definition();

        return match ($preset->kind) {
            ExternalPresetKind::Email => $preset->smtp?->hasFixedHost() === true
                ? [ConnectionStyle::Api, ConnectionStyle::Laravel, ConnectionStyle::Smtp]
                : [ConnectionStyle::Smtp, ConnectionStyle::Laravel],
            ExternalPresetKind::Database => [ConnectionStyle::Url, ConnectionStyle::Laravel, ConnectionStyle::Parts],
            ExternalPresetKind::Api => array_any($preset->variables, static fn (ExternalVariableSpec $variable): bool => $variable->laravel !== null)
                ? [ConnectionStyle::Api, ConnectionStyle::Laravel]
                : [ConnectionStyle::Api],
            ExternalPresetKind::Values => [ConnectionStyle::Api],
        };
    }

    /**
     * The style for an app of this framework: Laravel names for Laravel,
     * SMTP for Django (its own mail backend speaks SMTP), else the first.
     */
    public static function defaultStyle(ExternalSource $source, ?string $framework): ConnectionStyle
    {
        $styles = self::styles($source);

        return match (true) {
            $framework === 'laravel' && in_array(ConnectionStyle::Laravel, $styles, true) => ConnectionStyle::Laravel,
            $framework === 'django' && in_array(ConnectionStyle::Smtp, $styles, true) => ConnectionStyle::Smtp,
            default => $styles[0],
        };
    }

    /**
     * What a connection injects: key => reference template to the
     * service's own rows. Empty when the style doesn't apply.
     *
     * @return array<string, string>
     */
    public function connectionVariables(ExternalSource $source, ConnectionStyle $style, string $slug): array
    {
        if (! in_array($style, self::styles($source), true)) {
            return [];
        }

        $preset = $source->definition();
        $ref = static fn (string $key): string => "\${{{$slug}.{$key}}}";
        $engine = $preset->engine();

        if ($engine instanceof DatabaseEngine) {
            return $this->engines->for($engine)->connectionVariables($style, $slug);
        }

        if ($preset->isValues()) {
            $out = [];

            foreach ($source->keyNames() as $key) {
                $out[$key] = $ref($key);
            }

            return $out;
        }

        // The provider's own variables (an email preset's SMTP_* come from the SMTP rows).
        $own = array_values(array_filter($preset->variables, static fn (ExternalVariableSpec $variable): bool => ! $preset->sendsEmail() || ! $variable->isSmtp()));
        $providerNames = [];
        $laravelNames = [];

        foreach ($own as $variable) {
            foreach ([$variable->key, ...$variable->aliases] as $name) {
                $providerNames[$name] = $ref($variable->key);
            }

            foreach ($variable->laravel ?? [$variable->key] as $name) {
                $laravelNames[$name] = $ref($variable->key);
            }
        }

        if (! $preset->sendsEmail()) {
            return match ($style) {
                ConnectionStyle::Api => $providerNames,
                ConnectionStyle::Laravel => $laravelNames,
                default => [],
            };
        }

        $from = ['MAIL_FROM_ADDRESS' => $ref(self::FROM)];

        return match ($style) {
            ConnectionStyle::Api => [...$providerNames, ...$from, 'EMAIL_FROM' => $ref(self::FROM)],
            ConnectionStyle::Laravel => [
                // SMTP works without extra Composer packages; the provider's own
                // names come along for apps that set MAIL_MAILER themselves.
                'MAIL_MAILER' => 'smtp',
                'MAIL_URL' => $ref('SMTP_URL'),
                'MAIL_HOST' => $ref('SMTP_HOST'),
                'MAIL_PORT' => $ref('SMTP_PORT'),
                'MAIL_USERNAME' => $ref('SMTP_USERNAME'),
                'MAIL_PASSWORD' => $ref('SMTP_PASSWORD'),
                ...$from,
                ...$laravelNames,
            ],
            ConnectionStyle::Smtp => [
                'SMTP_URL' => $ref('SMTP_URL'),
                'SMTP_HOST' => $ref('SMTP_HOST'),
                'SMTP_PORT' => $ref('SMTP_PORT'),
                'SMTP_USERNAME' => $ref('SMTP_USERNAME'),
                'SMTP_PASSWORD' => $ref('SMTP_PASSWORD'),
                'SMTP_SECURE' => $ref('SMTP_SECURE'),
                // django-environ (env.email_url()) and Auth.js / Nodemailer.
                'EMAIL_URL' => $ref('EMAIL_URL'),
                'EMAIL_SERVER' => $ref('SMTP_URL'),
                'EMAIL_FROM' => $ref(self::FROM),
                'DEFAULT_FROM_EMAIL' => $ref(self::FROM),
                ...$from,
            ],
            default => [],
        };
    }

    /**
     * The SMTP password of Amazon SES for an IAM secret access key in a
     * region (AWS: "Obtaining Amazon SES SMTP credentials by converting
     * existing AWS credentials").
     */
    public static function sesSmtpPassword(#[SensitiveParameter] string $secretAccessKey, string $region): string
    {
        $signature = hash_hmac('sha256', '11111111', 'AWS4'.$secretAccessKey, true);

        foreach ([$region, 'ses', 'aws4_request', 'SendRawEmail'] as $part) {
            $signature = hash_hmac('sha256', $part, $signature, true);
        }

        return base64_encode("\x04".$signature);
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, array{string, VariableType}>
     */
    private function email(ExternalPresetDefinition $preset, #[SensitiveParameter] array $values): array
    {
        $from = $values[self::FROM];

        if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            throw DomainRuleViolation::on(self::FROM, 'Enter an email address, like hello@example.com.');
        }

        $smtp = $preset->smtp ?? throw new LogicException("{$preset->label()} has no SMTP template.");
        [$host, $port, $user, $password, $userSecret] = $smtp->isSes() ? $this->ses($values) : $this->smtp($preset, $smtp, $values);
        $rows = [];

        foreach ($preset->variables as $variable) {
            if (! $variable->isSmtp()) {
                $rows[$variable->key] = [$values[$variable->key] ?? '', $variable->secret ? VariableType::Secret : VariableType::Config];
            }
        }

        $implicitTls = $port === 465;
        $credentials = $user === '' ? '' : rawurlencode($user).($password === '' ? '' : ':'.rawurlencode($password)).'@';
        $urlType = $password === '' && ! $userSecret ? VariableType::Config : VariableType::Secret;

        return [
            ...$rows,
            self::FROM => [$from, VariableType::Config],
            'SMTP_HOST' => [$host, VariableType::Config],
            'SMTP_PORT' => [(string) $port, VariableType::Config],
            'SMTP_USERNAME' => [$user, $userSecret ? VariableType::Secret : VariableType::Config],
            'SMTP_PASSWORD' => [$password, VariableType::Secret],
            // Nodemailer's `secure`: TLS from the first byte (port 465).
            'SMTP_SECURE' => [$implicitTls ? 'true' : 'false', VariableType::Config],
            'SMTP_URL' => [($implicitTls ? 'smtps' : 'smtp')."://{$credentials}{$host}:{$port}", $urlType],
            // django-environ: smtp+ssl sets EMAIL_USE_SSL, smtp+tls EMAIL_USE_TLS (STARTTLS).
            'EMAIL_URL' => [($implicitTls ? 'smtp+ssl' : 'smtp+tls')."://{$credentials}{$host}:{$port}", $urlType],
        ];
    }

    /**
     * @param  array<string, string>  $values
     * @return array{string, int, string, string, bool}
     */
    private function ses(#[SensitiveParameter] array $values): array
    {
        $region = strtolower($values['AWS_REGION']);

        if (preg_match('/^[a-z]{2}(-[a-z]+)+-\d$/D', $region) !== 1) {
            throw DomainRuleViolation::on('AWS_REGION', 'Enter an AWS region, like eu-west-1.');
        }

        if (preg_match('/^[A-Z0-9]{16,128}$/D', $values['AWS_ACCESS_KEY_ID']) !== 1) {
            throw DomainRuleViolation::on('AWS_ACCESS_KEY_ID', 'An access key ID is letters and digits, like AKIA….');
        }

        return ["email-smtp.{$region}.amazonaws.com", 587, $values['AWS_ACCESS_KEY_ID'], self::sesSmtpPassword($values['AWS_SECRET_ACCESS_KEY'], $region), true];
    }

    /**
     * @param  array<string, string>  $values
     * @return array{string, int, string, string, bool}
     */
    private function smtp(ExternalPresetDefinition $preset, ExternalSmtpTemplate $smtp, #[SensitiveParameter] array $values): array
    {
        $hostField = ExternalSmtpTemplate::variableOf($smtp->host) ?? 'SMTP_HOST';
        $host = strtolower(rtrim(ExternalSmtpTemplate::render($smtp->host, $values), '.'));

        if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host) !== 1) {
            throw DomainRuleViolation::on($hostField, 'Enter the server’s host name, like smtp.example.com.');
        }

        $port = filter_var(ExternalSmtpTemplate::render($smtp->port, $values), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);

        if (! is_int($port)) {
            throw DomainRuleViolation::on(ExternalSmtpTemplate::variableOf($smtp->port) ?? 'SMTP_PORT', 'Enter a port from 1 to 65535, usually 587 or 465.');
        }

        $userVariable = ExternalSmtpTemplate::variableOf($smtp->username);
        $userSecret = $userVariable !== null && ! str_starts_with($userVariable, 'SMTP_') && ($preset->variable($userVariable)->secret ?? false);

        return [$host, $port, ExternalSmtpTemplate::render($smtp->username, $values), ExternalSmtpTemplate::render($smtp->password, $values), $userSecret];
    }

    /**
     * The rows of a database preset: the engine's own names, so the
     * engine's connection styles apply unchanged.
     *
     * @return array<string, array{string, VariableType}>
     */
    private function database(ExternalPresetDefinition $preset, #[SensitiveParameter] string $url): array
    {
        $engine = $preset->engine() ?? throw new LogicException("{$preset->label()} isn’t a database preset.");
        $field = $preset->urlKey();
        $schemes = self::schemes($engine);
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';

        if (! is_array($parts) || ! in_array($scheme, $schemes, true) || ($parts['host'] ?? '') === '') {
            throw DomainRuleViolation::on($field, 'Enter a URL starting with '.$schemes[0].'://, with the host.');
        }

        $driver = $this->engines->for($engine);
        $values = [
            ConnectionPart::Url->value => $url,
            ConnectionPart::Host->value => strtolower($parts['host']),
            ConnectionPart::Port->value => (string) ($parts['port'] ?? $driver->port()),
            ConnectionPart::User->value => rawurldecode($parts['user'] ?? ''),
            ConnectionPart::Password->value => rawurldecode($parts['pass'] ?? ''),
            ConnectionPart::Database->value => rawurldecode(ltrim($parts['path'] ?? '', '/')),
        ];
        $rows = [];

        foreach ($driver->exportedKeys() as $key) {
            $part = null;

            foreach ([ConnectionPart::Url, ConnectionPart::Host, ConnectionPart::Port, ConnectionPart::User, ConnectionPart::Password, ConnectionPart::Database] as $candidate) {
                if ($driver->exportedKey($candidate) === $key) {
                    $part = $candidate;
                }
            }

            // A second URL name (MongoDB's DATABASE_URL next to MONGO_URL).
            $part ??= $key === 'DATABASE_URL' ? ConnectionPart::Url : null;

            if ($part === null) {
                continue;
            }

            $secret = $part === ConnectionPart::Url || $part === ConnectionPart::Password;
            $rows[$key] = [$values[$part->value], $secret ? VariableType::Secret : VariableType::Config];
        }

        return $rows;
    }

    /**
     * The URL schemes of an engine, the documented one first.
     *
     * @return list<string>
     */
    public static function schemes(DatabaseEngine $engine): array
    {
        return match ($engine) {
            DatabaseEngine::Postgres => ['postgres', 'postgresql'],
            DatabaseEngine::MySql, DatabaseEngine::MariaDb => ['mysql', 'mariadb'],
            DatabaseEngine::MongoDb => ['mongodb', 'mongodb+srv'],
            default => ['redis', 'rediss'],
        };
    }

    private function lower(string $label): string
    {
        return preg_match('/^[A-Z]{2}/', $label) === 1 ? $label : lcfirst($label);
    }
}
