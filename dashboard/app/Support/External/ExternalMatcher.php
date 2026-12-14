<?php

declare(strict_types=1);

namespace App\Support\External;

use App\Enums\DatabaseEngine;
use App\Enums\External\ExternalPresetKind;
use SensitiveParameter;

/**
 * Finds outside services in one app's variables (D162): pure, over names
 * and values in memory, never sending anything anywhere. A provider needs
 * a signal of its own: a name only it uses (`STRIPE_SECRET_KEY`), a value
 * with its documented prefix (`sk_live_…` under any name that isn't
 * another provider's) or a URL at its host (a database at `neon.tech`, a
 * Sentry DSN); an SMTP host variable naming its server counts for email
 * providers. Then every variable known by one of the preset's names fills
 * its field and becomes a reference to the node's row.
 *
 * Generic presets come last: a database URL at a public host nobody
 * branded claims becomes "Postgres", a public SMTP host "SMTP server".
 * Names-only matching (values null: a `.env.example`) uses the names
 * alone and finds no database.
 */
final class ExternalMatcher
{
    /** Where an app keeps its sender address. */
    public const array FROM_NAMES = ['MAIL_FROM_ADDRESS', 'EMAIL_FROM', 'DEFAULT_FROM_EMAIL', 'SMTP_FROM', 'MAIL_FROM'];

    /** SMTP settings by part, as Laravel, Django, Nodemailer and others name them, and the node's row each references. */
    public const array SMTP_NAMES = [
        'SMTP_HOST' => ['SMTP_HOST', 'MAIL_HOST', 'EMAIL_HOST', 'SMTP_SERVER'],
        'SMTP_PORT' => ['SMTP_PORT', 'MAIL_PORT', 'EMAIL_PORT'],
        'SMTP_USERNAME' => ['SMTP_USERNAME', 'SMTP_USER', 'MAIL_USERNAME', 'EMAIL_HOST_USER', 'SMTP_LOGIN'],
        'SMTP_PASSWORD' => ['SMTP_PASSWORD', 'SMTP_PASS', 'MAIL_PASSWORD', 'EMAIL_HOST_PASSWORD'],
    ];

    /**
     * @param  array<string, string|null>  $variables  name => literal value; null: the value is unknown (names only)
     * @param  list<ExternalPresetDefinition>|null  $presets  default: the catalog
     * @return list<ExternalMatch>
     */
    public static function match(#[SensitiveParameter] array $variables, ?array $presets = null): array
    {
        $presets ??= array_values(ExternalCatalog::all());
        // Providers first, so a branded host wins over the generic preset.
        usort($presets, static fn (ExternalPresetDefinition $a, ExternalPresetDefinition $b): int => (int) ! $a->provider <=> (int) ! $b->provider);

        $owned = [];

        foreach ($presets as $preset) {
            foreach ($preset->variables as $variable) {
                foreach ($variable->names() as $name) {
                    $owned[$name][] = $preset->id;
                }
            }
        }

        $claimed = [];
        $matches = [];

        foreach ($presets as $preset) {
            $found = match ($preset->kind) {
                ExternalPresetKind::Values => [],
                ExternalPresetKind::Database => self::databases($preset, $variables, $claimed),
                default => self::provider($preset, $variables, $claimed, $owned),
            };

            foreach ($found as $match) {
                foreach (array_keys($match->refs) as $key) {
                    // A sender address can serve two email services.
                    if (! in_array($key, self::FROM_NAMES, true)) {
                        $claimed[$key] = true;
                    }
                }

                $matches[] = $match;
            }
        }

        return $matches;
    }

    /**
     * @param  array<string, string|null>  $variables
     * @param  array<string, true>  $claimed
     * @param  array<string, list<string>>  $owned  name => presets that use it
     * @return list<ExternalMatch>
     */
    private static function provider(ExternalPresetDefinition $preset, #[SensitiveParameter] array $variables, array $claimed, array $owned): array
    {
        $names = [];

        foreach ($preset->variables as $variable) {
            // The key itself first: it wins over an alias for the same field.
            foreach ($variable->names() as $name) {
                $names[$name] ??= $variable->key;
            }
        }

        $evidence = [];
        /** @var array<string, string> $byValue the app's variable => the field a value signal points it at */
        $byValue = [];

        foreach ($variables as $key => $value) {
            if (isset($claimed[$key])) {
                continue;
            }

            if (in_array($key, $preset->detect->keys, true)) {
                $evidence[] = $key;

                continue;
            }

            // A value prefix counts under a name no other provider uses.
            $foreign = array_diff($owned[$key] ?? [], [$preset->id]) !== [];

            if ($value === null || $value === '' || $foreign) {
                continue;
            }

            foreach ($preset->detect->values as $signal) {
                if (preg_match('~'.$signal['pattern'].'~', $value) === 1) {
                    $evidence[] = $key;
                    $byValue[$key] = $signal['variable'];

                    continue 2;
                }
            }

            $host = self::host($value);

            foreach ($preset->detect->hosts as $signal) {
                if ($host !== null && self::onHost($host, $signal['suffix'])) {
                    $evidence[] = $key;
                    $byValue[$key] = $signal['variable'];

                    continue 2;
                }
            }
        }

        $smtp = $preset->sendsEmail() ? $preset->smtp : null;
        $smtpHost = null;

        // An SMTP host variable naming the provider's server, or for the
        // generic SMTP preset any host on the internet.
        if ($smtp instanceof ExternalSmtpTemplate && ! $smtp->isSes()) {
            foreach (self::SMTP_NAMES['SMTP_HOST'] as $key) {
                $value = $variables[$key] ?? null;

                if (isset($claimed[$key]) || $value === null || $value === '') {
                    continue;
                }

                $value = strtolower(rtrim(trim($value), '.'));
                $hostVariable = ExternalSmtpTemplate::variableOf($smtp->host);
                $choices = $hostVariable === null ? [] : array_keys($preset->variable($hostVariable)->choices ?? []);
                $ours = match (true) {
                    $hostVariable === null => $value === strtolower($smtp->host),
                    $choices !== [] => in_array($value, $choices, true),
                    default => self::publicHost($value),
                };

                if ($ours) {
                    $evidence[] = $key;
                    $smtpHost = $key;

                    break;
                }
            }
        }

        if ($evidence === []) {
            return [];
        }

        $fields = [];
        $refs = [];

        // Exact keys before aliases, so STRIPE_SECRET_KEY beats STRIPE_SECRET for the value.
        $order = array_keys($variables);
        usort($order, static fn (string $a, string $b): int => (int) (($names[$a] ?? null) !== $a) <=> (int) (($names[$b] ?? null) !== $b));

        foreach ($order as $key) {
            $field = $byValue[$key] ?? $names[$key] ?? null;

            if ($field === null || isset($claimed[$key])) {
                continue;
            }

            $value = (string) $variables[$key];

            if (! isset($fields[$field]) || ($fields[$field] === '' && $value !== '')) {
                $fields[$field] = $value;
            }

            $refs[$key] = $field;
        }

        if ($smtpHost !== null) {
            foreach (self::SMTP_NAMES as $row => $candidates) {
                $part = match ($row) {
                    'SMTP_HOST' => $smtp->host,
                    'SMTP_PORT' => $smtp->port,
                    'SMTP_USERNAME' => $smtp->username,
                    default => $smtp->password,
                };
                $target = ExternalSmtpTemplate::variableOf($part);

                foreach ($candidates as $key) {
                    if (! array_key_exists($key, $variables) || isset($claimed[$key])) {
                        continue;
                    }

                    // The provider's own field when the part is one ({SENDGRID_API_KEY}).
                    if ($target !== null && ($fields[$target] ?? '') === '') {
                        $fields[$target] = (string) $variables[$key];
                    }

                    $refs[$key] = $row;

                    break;
                }
            }
        }

        if ($preset->sendsEmail()) {
            foreach (self::FROM_NAMES as $key) {
                $value = $variables[$key] ?? null;

                if (array_key_exists($key, $variables) && ($value === null || filter_var($value, FILTER_VALIDATE_EMAIL) !== false)) {
                    $fields[ExternalPresetVariables::FROM] = (string) $value;
                    $refs[$key] = ExternalPresetVariables::FROM;

                    break;
                }
            }
        }

        $missing = [];
        $namesOnly = in_array(null, $variables, true);

        foreach ([...$preset->variables, ...($preset->sendsEmail() ? [new ExternalVariableSpec(ExternalPresetVariables::FROM, 'From address')] : [])] as $variable) {
            $filled = array_key_exists($variable->key, $fields) && ($namesOnly || $fields[$variable->key] !== '');

            if ($variable->required && ! $filled) {
                $missing[] = $variable->key;
            }
        }

        return [new ExternalMatch($preset, $fields, $refs, array_values(array_unique($evidence)), $missing)];
    }

    /**
     * Connection URLs of the preset's engine at a host on the internet:
     * one match per distinct URL (DATABASE_URL and DIRECT_URL at two
     * endpoints are two).
     *
     * @param  array<string, string|null>  $variables
     * @param  array<string, true>  $claimed
     * @return list<ExternalMatch>
     */
    private static function databases(ExternalPresetDefinition $preset, #[SensitiveParameter] array $variables, array $claimed): array
    {
        $engine = $preset->engine();

        if (! $engine instanceof DatabaseEngine) {
            return [];
        }

        $schemes = ExternalPresetVariables::schemes($engine);
        /** @var array<string, array{value: string, keys: list<string>}> $urls */
        $urls = [];

        foreach ($variables as $key => $value) {
            if (isset($claimed[$key]) || $value === null || $value === '') {
                continue;
            }

            $parts = parse_url(trim($value));

            if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), $schemes, true)) {
                continue;
            }

            $host = strtolower($parts['host'] ?? '');

            if (! self::publicHost($host)) {
                continue;
            }

            if ($preset->detect->hosts !== [] && ! array_any($preset->detect->hosts, static fn (array $signal): bool => self::onHost($host, $signal['suffix']))) {
                continue;
            }

            $urls[$value] ??= ['value' => trim($value), 'keys' => []];
            $urls[$value]['keys'][] = $key;
        }

        return array_values(array_map(static fn (array $url): ExternalMatch => new ExternalMatch(
            $preset,
            [$preset->urlKey() => $url['value']],
            array_fill_keys($url['keys'], $preset->urlKey()),
            $url['keys'],
            [],
        ), $urls));
    }

    /** The host of a URL value, lowercased; null when it isn't one. */
    private static function host(string $value): ?string
    {
        if (! str_contains($value, '://')) {
            return null;
        }

        $host = parse_url(trim($value), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    private static function onHost(string $host, string $suffix): bool
    {
        return $host === $suffix || str_ends_with($host, '.'.$suffix);
    }

    /**
     * A name on the internet: dotted, not a private suffix, not a private
     * or loopback address (a source's private network isn't reachable,
     * and `mailpit` or `127.0.0.1` is the app's own dev setup).
     */
    public static function publicHost(string $host): bool
    {
        $host = trim($host, '[]');

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return str_contains($host, '.')
            && preg_match('/^[a-z0-9.-]+$/D', $host) === 1
            && preg_match('/\.(internal|local|localhost|lan|home|test|example|invalid|docker)$/D', $host) !== 1;
    }
}
