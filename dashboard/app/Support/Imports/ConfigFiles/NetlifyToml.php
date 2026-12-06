<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * Parses a site's `netlify.toml`
 * (https://docs.netlify.com/build/configure-builds/file-based-configuration/):
 * `[build]` and `[context.*]` settings and environments, `[[redirects]]`,
 * `[[headers]]`, scheduled functions (`[functions."name"] schedule`),
 * `[[edge_functions]]` and `[[plugins]]`. Pure. Limits: 256 KB, 1024
 * rules per list.
 */
final class NetlifyToml
{
    public const string FILE = 'netlify.toml';

    public const int MAX_BYTES = 256 * 1024;

    public const int MAX_RULES = 1024;

    /**
     * @throws ConfigFileInvalid
     */
    public static function parse(string $content): NetlifyConfig
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw ConfigFileInvalid::tooLarge(self::FILE, self::MAX_BYTES);
        }

        $toml = NetlifyTomlSyntax::decode($content, self::FILE);
        $build = self::table($toml, 'build');
        $contexts = self::table($toml, 'context');
        $production = self::table($contexts, 'production');
        $notes = [];

        $environment = [];

        if (($values = self::strings(self::table($build, 'environment'))) !== []) {
            $environment['build'] = $values;
        }

        foreach ($contexts as $name => $context) {
            if (is_array($context) && ($values = self::strings(self::table($context, 'environment'))) !== []) {
                $environment[(string) $name] = $values;
            }
        }

        $redirects = [];

        foreach (self::rows($toml, 'redirects', $notes) as $rule) {
            $from = self::string($rule, 'from');
            $to = self::string($rule, 'to');

            if ($from === null || $to === null) {
                continue;
            }

            $status = is_int($rule['status'] ?? null) ? $rule['status'] : 301;
            $conditional = ! empty($rule['query']) || ! empty($rule['conditions']) || ! empty($rule['headers']) || isset($rule['signed']);
            $redirects[] = new PathRule($from, $to, $status, ($rule['force'] ?? false) === true, $conditional);
        }

        $headers = [];

        foreach (self::rows($toml, 'headers', $notes) as $rule) {
            $path = self::string($rule, 'for');
            $set = [];

            foreach (self::table($rule, 'values') as $name => $value) {
                $name = (string) $name;
                $value = match (true) {
                    is_string($value) => $value,
                    is_int($value), is_float($value) => (string) $value,
                    is_array($value) => implode(', ', array_filter($value, is_string(...))),
                    default => null,
                };

                if ($value !== null) {
                    $set[$name] = NetlifyHeaders::value($name, $value, $set[$name] ?? null);
                }
            }

            if ($path !== null && $set !== []) {
                $headers[] = new HeaderRule($path, $set);
            }
        }

        $schedules = [];

        foreach (self::table($toml, 'functions') as $name => $config) {
            if (is_array($config) && ($cron = self::string($config, 'schedule')) !== null) {
                $schedules[(string) $name] = $cron;
            }
        }

        $edge = [];

        foreach (self::rows($toml, 'edge_functions', $notes) as $declaration) {
            if (($function = self::string($declaration, 'function')) !== null && ! in_array($function, $edge, true)) {
                $edge[] = $function;
            }
        }

        $plugins = [];

        foreach (self::rows($toml, 'plugins', $notes) as $plugin) {
            if (($package = self::string($plugin, 'package')) !== null) {
                $plugins[] = $package;
            }
        }

        $functions = self::table($toml, 'functions');

        return new NetlifyConfig(
            base: self::string($build, 'base'),
            command: self::string($build, 'command'),
            publish: self::string($build, 'publish'),
            functions: self::string($build, 'functions') ?? self::string($functions, 'directory'),
            productionCommand: self::string($production, 'command'),
            productionPublish: self::string($production, 'publish'),
            environment: $environment,
            redirects: $redirects,
            headers: $headers,
            schedules: $schedules,
            edgeFunctions: $edge,
            plugins: $plugins,
            notes: $notes,
        );
    }

    /**
     * @param  array<array-key, mixed>  $table
     * @return array<array-key, mixed>
     */
    private static function table(array $table, string $key): array
    {
        $value = $table[$key] ?? [];

        return is_array($value) && ! array_is_list($value) ? $value : [];
    }

    /**
     * @param  array<array-key, mixed>  $toml
     * @param  list<string>  $notes
     * @return list<array<array-key, mixed>>
     */
    private static function rows(array $toml, string $key, array &$notes): array
    {
        $value = $toml[$key] ?? [];
        $rows = is_array($value) && array_is_list($value) ? array_values(array_filter($value, is_array(...))) : [];

        if (count($rows) > self::MAX_RULES) {
            $notes[] = self::FILE.' has more than '.self::MAX_RULES." {$key} entries; launchroom read the first ".self::MAX_RULES.'.';
            $rows = array_slice($rows, 0, self::MAX_RULES);
        }

        return $rows;
    }

    /**
     * Scalar entries of a table as strings (TOML lets values be numbers or booleans).
     *
     * @param  array<array-key, mixed>  $table
     * @return array<string, string>
     */
    private static function strings(array $table): array
    {
        $out = [];

        foreach ($table as $key => $value) {
            $string = match (true) {
                is_string($value) => $value,
                is_bool($value) => $value ? 'true' : 'false',
                is_int($value), is_float($value) => (string) $value,
                default => null,
            };

            if ($string !== null) {
                $out[(string) $key] = $string;
            }
        }

        return $out;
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
