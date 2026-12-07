<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * Parses a Fly.io app's `fly.toml` (https://docs.fly.io/reference/configuration):
 * `[build]` (dockerfile, build-target, image, builder, buildpacks),
 * `[deploy] release_command`, `[env]`, `[processes]`, `[http_service]`
 * (internal_port, processes, the first HTTP check's path) or the first
 * `[[services]]`, `[[mounts]]`; `[[statics]]` and `[mounts]` beyond what
 * launchroom keeps become notes. Pure. Limits: 64 KB, 64 process groups,
 * 500 variables, 32 mounts.
 */
final class FlyToml
{
    public const string FILE = 'fly.toml';

    public const int MAX_BYTES = 64 * 1024;

    public const int MAX_PROCESSES = 64;

    public const int MAX_VARIABLES = 500;

    public const int MAX_MOUNTS = 32;

    /**
     * @throws ConfigFileInvalid
     */
    public static function parse(string $content): FlyTomlConfig
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw ConfigFileInvalid::tooLarge(self::FILE, self::MAX_BYTES);
        }

        $toml = NetlifyTomlSyntax::decode($content, self::FILE);
        $build = self::table($toml, 'build');
        $notes = [];

        $env = self::strings(self::table($toml, 'env'));

        if (count($env) > self::MAX_VARIABLES) {
            $notes[] = self::FILE.' sets more than '.self::MAX_VARIABLES.' variables in [env]; launchroom read the first '.self::MAX_VARIABLES.'.';
            $env = array_slice($env, 0, self::MAX_VARIABLES, true);
        }

        $processes = self::strings(self::table($toml, 'processes'));

        if (count($processes) > self::MAX_PROCESSES) {
            $notes[] = self::FILE.' has more than '.self::MAX_PROCESSES.' process groups; launchroom read the first '.self::MAX_PROCESSES.'.';
            $processes = array_slice($processes, 0, self::MAX_PROCESSES, true);
        }

        $http = self::table($toml, 'http_service');
        $service = $http !== [] ? $http : (self::rows($toml, 'services')[0] ?? []);
        $check = self::rows($http, 'checks')[0] ?? self::rows($service, 'http_checks')[0] ?? [];
        $port = $service['internal_port'] ?? null;

        if (count(self::rows($toml, 'services')) > ($http === [] ? 1 : 0)) {
            $notes[] = self::FILE.' defines more than one service; launchroom serves the first one’s port.';
        }

        $statics = self::rows($toml, 'statics');

        if ($statics !== []) {
            $notes[] = self::FILE.' serves static files from the image at '.implode(', ', array_filter(array_map(static fn (array $row): ?string => self::string($row, 'url_prefix'), $statics))).'; launchroom serves every path from the app, so the app must serve them itself.';
        }

        $mounts = [];
        // `[mounts]` (one table) and `[[mounts]]` (an array of tables) are both valid.
        $mountRows = isset($toml['mounts']) && is_array($toml['mounts']) && ! array_is_list($toml['mounts']) ? [$toml['mounts']] : self::rows($toml, 'mounts');

        foreach (array_slice($mountRows, 0, self::MAX_MOUNTS) as $row) {
            $source = self::string($row, 'source');
            $destination = self::string($row, 'destination');

            if ($source !== null && $destination !== null) {
                $mounts[] = new FlyTomlMount($source, $destination, self::list($row, 'processes'));
            }
        }

        return new FlyTomlConfig(
            app: self::string($toml, 'app'),
            dockerfile: self::string($build, 'dockerfile'),
            target: self::string($build, 'build-target'),
            image: self::string($build, 'image'),
            buildpacks: self::string($build, 'builder') !== null || self::list($build, 'buildpacks') !== [],
            releaseCommand: self::string(self::table($toml, 'deploy'), 'release_command'),
            env: $env,
            processes: $processes,
            internalPort: is_int($port) && $port > 0 && $port < 65536 ? $port : null,
            httpProcesses: self::list($service, 'processes'),
            healthPath: ($path = self::string($check, 'path')) !== null && str_starts_with($path, '/') ? $path : null,
            mounts: $mounts,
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
     * @param  array<array-key, mixed>  $table
     * @return list<array<array-key, mixed>>
     */
    private static function rows(array $table, string $key): array
    {
        $value = $table[$key] ?? [];

        return is_array($value) && array_is_list($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    /**
     * @param  array<array-key, mixed>  $table
     * @return list<string>
     */
    private static function list(array $table, string $key): array
    {
        $value = $table[$key] ?? [];

        return is_array($value) ? array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) && $item !== '')) : [];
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
