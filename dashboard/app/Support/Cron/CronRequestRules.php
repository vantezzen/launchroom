<?php

declare(strict_types=1);

namespace App\Support\Cron;

use App\Data\Services\CronRequest;
use App\Support\Protocol\Grammar;
use App\Support\Protocol\Limits;
use App\Support\Variables\VariableKey;
use SensitiveParameter;

/**
 * The rules of a request-path cron (D139), the same launchroomd enforces on
 * `NodeState.cronRequests` (daemon/internal/state): the path is an absolute
 * request path with an optional query (protocol grammar `httpPath`, not
 * `//`, at most 1024 characters); at most 16 headers, each named by the
 * `httpHeaderName` grammar, none of the framing or forwarding headers
 * launchroom sets itself, values without line breaks and at most 4096
 * bytes. A value may name the cron's variables as `${NAME}`; they are
 * filled in when the server's state is rendered ({@see resolve()}).
 */
final class CronRequestRules
{
    public const int MAX_PATH_LENGTH = 1024;

    public const int MAX_HEADERS = Limits::CRON_REQUEST_HEADERS;

    public const int MAX_VALUE_BYTES = Limits::CRON_REQUEST_HEADER_BYTES;

    /** Headers launchroomd refuses: framing, hop-by-hop and the ones it sets itself (lowercase). */
    public const array FORBIDDEN_HEADERS = [
        'host', 'content-length', 'transfer-encoding', 'connection', 'upgrade', 'te', 'trailer', 'keep-alive',
        'proxy-authorization', 'proxy-connection', 'expect', 'forwarded', 'x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto',
    ];

    private const string REFERENCE = '/\$\{('.VariableKey::BODY.')\}/';

    /**
     * Problems by field, relative to the request (`path`, `headers.0.name`).
     *
     * @return array<string, string>
     */
    public static function errors(CronRequest $request): array
    {
        $errors = [];

        if (($problem = self::pathError($request->path)) !== null) {
            $errors['path'] = $problem;
        }

        if (count($request->headers) > self::MAX_HEADERS) {
            $errors['headers'] = 'Send at most '.self::MAX_HEADERS.' headers.';
        }

        $seen = [];

        foreach ($request->headers as $index => $header) {
            $name = strtolower($header->name);

            if (($problem = self::nameError($header->name)) !== null) {
                $errors["headers.{$index}.name"] = $problem;
            } elseif (isset($seen[$name])) {
                $errors["headers.{$index}.name"] = "{$header->name} is already in the list.";
            }

            $seen[$name] = true;

            if (($problem = self::valueError($header->value)) !== null) {
                $errors["headers.{$index}.value"] = $problem;
            }
        }

        return $errors;
    }

    public static function pathError(string $path): ?string
    {
        if ($path === '' || ! str_starts_with($path, '/')) {
            return 'Start the path with /, for example /api/cron.';
        }

        if (strlen($path) > self::MAX_PATH_LENGTH) {
            return 'Keep the path under '.self::MAX_PATH_LENGTH.' characters.';
        }

        if (str_starts_with($path, '//')) {
            return 'Use a path on the app, starting with a single /.';
        }

        if (preg_match(Grammar::HTTP_PATH, $path) !== 1) {
            return 'Use letters, digits and - . _ ~ ! $ & \' ( ) * + , ; = : @ % / ? only. Encode other characters, such as a space as %20.';
        }

        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $path) === 1) {
            return 'A % starts an encoded character, such as %20.';
        }

        return null;
    }

    public static function nameError(string $name): ?string
    {
        if (preg_match(Grammar::HTTP_HEADER_NAME, $name) !== 1) {
            return 'Use letters, digits and -, such as X-Cron-Key.';
        }

        if (in_array(strtolower($name), self::FORBIDDEN_HEADERS, true)) {
            return "launchroom sets {$name} itself.";
        }

        return null;
    }

    public static function valueError(#[SensitiveParameter] string $value): ?string
    {
        if (strlen($value) > self::MAX_VALUE_BYTES) {
            return 'Keep the value under '.self::MAX_VALUE_BYTES.' bytes.';
        }

        if (preg_match('/[\r\n\0]/', $value) === 1) {
            return 'A header value is one line.';
        }

        // Every ${ starts a variable reference.
        $rest = preg_replace(self::REFERENCE, '', $value) ?? $value;

        if (str_contains($rest, '${')) {
            return 'Write variables as ${NAME}, such as ${CRON_SECRET}.';
        }

        return null;
    }

    /**
     * The variables a value names.
     *
     * @return list<string>
     */
    public static function references(string $value): array
    {
        preg_match_all(self::REFERENCE, $value, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * The header value with its `${NAME}` references filled from $env; a
     * variable the cron doesn't have is sent empty. Null when the result
     * isn't a valid header value (a variable with a line break): the cron
     * is then left out rather than sent without it.
     *
     * @param  array<string, string>  $env
     */
    public static function resolve(string $value, #[SensitiveParameter] array $env): ?string
    {
        $resolved = preg_replace_callback(self::REFERENCE, static fn (array $match): string => $env[$match[1]] ?? '', $value);

        return is_string($resolved) && self::sendable($resolved) ? $resolved : null;
    }

    /**
     * Whether launchroomd sends this value: one line, at most 4096 bytes.
     */
    public static function sendable(#[SensitiveParameter] string $value): bool
    {
        return strlen($value) <= self::MAX_VALUE_BYTES && preg_match('/[\r\n\0]/', $value) !== 1;
    }
}
