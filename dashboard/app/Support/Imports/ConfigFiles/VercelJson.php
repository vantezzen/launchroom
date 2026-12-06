<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

use JsonException;

/**
 * Parses a project's `vercel.json` (https://vercel.com/docs/project-configuration):
 * crons, redirects, rewrites, headers, the `functions` runtimes and the
 * build overrides. Pure; unknown keys are ignored, malformed entries
 * skipped. Limits: 256 KB, 1024 rules per list.
 */
final class VercelJson
{
    public const string FILE = 'vercel.json';

    public const int MAX_BYTES = 256 * 1024;

    public const int MAX_RULES = 1024;

    /**
     * @throws ConfigFileInvalid
     */
    public static function parse(string $content): VercelConfig
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw ConfigFileInvalid::tooLarge(self::FILE, self::MAX_BYTES);
        }

        try {
            $json = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ConfigFileInvalid::syntax(self::FILE);
        }

        if (! is_array($json) || array_is_list($json) && $json !== []) {
            throw ConfigFileInvalid::syntax(self::FILE);
        }

        $notes = [];

        $crons = [];

        foreach (self::list($json, 'crons', $notes) as $cron) {
            $path = self::string($cron, 'path');
            $schedule = self::string($cron, 'schedule');

            if ($path !== null && $schedule !== null && str_starts_with($path, '/')) {
                $crons[] = ['path' => $path, 'schedule' => $schedule];
            }
        }

        $redirects = [];

        foreach (self::list($json, 'redirects', $notes) as $rule) {
            $from = self::string($rule, 'source');
            $to = self::string($rule, 'destination');

            if ($from === null || $to === null) {
                continue;
            }

            $status = is_int($rule['statusCode'] ?? null) && in_array($rule['statusCode'], [301, 302, 303, 307, 308], true)
                ? $rule['statusCode']
                : (($rule['permanent'] ?? true) === false ? 307 : 308);
            $redirects[] = new PathRule($from, $to, $status, conditional: self::conditional($rule));
        }

        $rewrites = [];

        foreach (self::list($json, 'rewrites', $notes) as $rule) {
            $from = self::string($rule, 'source');
            $to = self::string($rule, 'destination');

            if ($from !== null && $to !== null) {
                $rewrites[] = new PathRule($from, $to, 200, conditional: self::conditional($rule));
            }
        }

        $headers = [];

        foreach (self::list($json, 'headers', $notes) as $rule) {
            $path = self::string($rule, 'source');

            if ($path === null) {
                continue;
            }

            $set = [];

            foreach (is_array($rule['headers'] ?? null) ? $rule['headers'] : [] as $header) {
                $key = is_array($header) ? self::string($header, 'key') : null;
                $value = is_array($header) && is_string($header['value'] ?? null) ? $header['value'] : null;

                if ($key !== null && $value !== null) {
                    $set[$key] = isset($set[$key]) ? $set[$key].', '.$value : $value;
                }
            }

            if ($set !== []) {
                $headers[] = new HeaderRule($path, $set, self::conditional($rule));
            }
        }

        $functions = [];

        foreach (is_array($json['functions'] ?? null) ? $json['functions'] : [] as $pattern => $config) {
            if (is_string($pattern) && count($functions) < self::MAX_RULES) {
                $functions[$pattern] = is_array($config) ? self::string($config, 'runtime') : null;
            }
        }

        $routes = is_array($json['routes'] ?? null) ? count($json['routes']) : 0;

        return new VercelConfig(
            crons: $crons,
            redirects: $redirects,
            rewrites: $rewrites,
            headers: $headers,
            functions: $functions,
            framework: self::string($json, 'framework'),
            buildCommand: self::string($json, 'buildCommand'),
            installCommand: self::string($json, 'installCommand'),
            outputDirectory: self::string($json, 'outputDirectory'),
            legacyRoutes: $routes,
            notes: $notes,
        );
    }

    /**
     * The objects of a list field, at most MAX_RULES (a note says what was cut).
     *
     * @param  array<array-key, mixed>  $json
     * @param  list<string>  $notes
     * @return list<array<array-key, mixed>>
     */
    private static function list(array $json, string $key, array &$notes): array
    {
        $value = $json[$key] ?? [];
        $rows = is_array($value) ? array_values(array_filter($value, is_array(...))) : [];

        if (count($rows) > self::MAX_RULES) {
            $notes[] = self::FILE.' has more than '.self::MAX_RULES." {$key}; launchroom read the first ".self::MAX_RULES.'.';
            $rows = array_slice($rows, 0, self::MAX_RULES);
        }

        return $rows;
    }

    /**
     * @param  array<array-key, mixed>  $rule
     */
    private static function conditional(array $rule): bool
    {
        return ! empty($rule['has']) || ! empty($rule['missing']);
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private static function string(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
