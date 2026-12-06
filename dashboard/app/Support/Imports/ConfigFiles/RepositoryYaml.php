<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The YAML of a repository config file (`heroku.yml`, `render.yaml`) with
 * hard limits, like Compose files (docs/17 §2.2): no PHP objects,
 * constants or custom tags, a size cap, ≤ 64 aliases, ≤ 20 000 values
 * after alias expansion and nesting ≤ 32. The top level is a mapping.
 */
final class RepositoryYaml
{
    public const int MAX_ALIASES = 64;

    public const int MAX_NODES = 20000;

    public const int MAX_DEPTH = 32;

    /**
     * @return array<array-key, mixed>
     *
     * @throws ConfigFileInvalid
     */
    public static function parse(string $yaml, string $file, int $maxBytes): array
    {
        if (strlen($yaml) > $maxBytes) {
            throw ConfigFileInvalid::tooLarge($file, $maxBytes);
        }

        if (! mb_check_encoding($yaml, 'UTF-8') || preg_match_all('/(?:^|[\s\[{,:-])\*[^\s,\]}]+/m', $yaml) > self::MAX_ALIASES) {
            throw ConfigFileInvalid::syntax($file);
        }

        if (trim($yaml) === '') {
            return [];
        }

        try {
            $data = Yaml::parse($yaml, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (ParseException $e) {
            throw ConfigFileInvalid::syntax($file, $e->getParsedLine() > 0 ? $e->getParsedLine() : null);
        }

        if ($data === null) {
            return [];
        }

        if (! is_array($data) || (array_is_list($data) && $data !== [])) {
            throw ConfigFileInvalid::syntax($file);
        }

        $nodes = 0;
        self::measure($data, 1, $nodes, $file);

        return $data;
    }

    /**
     * @param  array<array-key, mixed>  $node
     *
     * @throws ConfigFileInvalid
     */
    private static function measure(array $node, int $depth, int &$nodes, string $file): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw ConfigFileInvalid::syntax($file);
        }

        foreach ($node as $value) {
            if (++$nodes > self::MAX_NODES) {
                throw ConfigFileInvalid::syntax($file);
            }

            if (is_array($value)) {
                self::measure($value, $depth + 1, $nodes, $file);
            }
        }
    }

    /**
     * A string scalar of a decoded mapping (numbers and booleans as text), trimmed; null when missing or empty.
     *
     * @param  array<array-key, mixed>  $row
     */
    public static function string(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        $text = match (true) {
            is_string($value) => trim($value),
            is_int($value), is_float($value) => (string) $value,
            is_bool($value) => $value ? 'true' : 'false',
            default => null,
        };

        return $text === null || $text === '' ? null : $text;
    }

    /**
     * A mapping of a decoded mapping, or [] when missing or not a mapping.
     *
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    public static function map(array $row, string $key): array
    {
        $value = $row[$key] ?? null;

        return is_array($value) ? $value : [];
    }

    /**
     * The mappings of a decoded list (anything else is skipped).
     *
     * @param  array<array-key, mixed>  $row
     * @return list<array<array-key, mixed>>
     */
    public static function rows(array $row, string $key): array
    {
        $value = $row[$key] ?? null;

        return is_array($value) && array_is_list($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    /**
     * A command written as a list (`["bundle", "exec", "rails", "s"]`) as
     * one shell string, arguments quoted where a shell would split them;
     * a string stays as written.
     */
    public static function command(mixed $command): ?string
    {
        if (is_string($command)) {
            return trim($command) === '' ? null : trim($command);
        }

        if (! is_array($command) || ! array_is_list($command)) {
            return null;
        }

        $parts = [];

        foreach ($command as $part) {
            if (! is_string($part) && ! is_int($part)) {
                return null;
            }

            $part = (string) $part;
            $parts[] = preg_match('~^[A-Za-z0-9_@%+=:,./-]+$~', $part) === 1 ? $part : "'".str_replace("'", "'\\''", $part)."'";
        }

        return $parts === [] ? null : implode(' ', $parts);
    }
}
