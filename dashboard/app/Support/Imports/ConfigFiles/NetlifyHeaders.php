<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * Parses Netlify's `_headers` file
 * (https://docs.netlify.com/manage/routing/headers/): a path pattern on
 * its own line, then indented `Name: value` lines. `#` comments. A
 * `Basic-Auth` value is a password and is dropped here (the rule keeps the
 * name with an empty value, so callers can say it isn't imported).
 * Limits: 256 KB, 1024 rules.
 */
final class NetlifyHeaders
{
    public const string FILE = '_headers';

    public const int MAX_BYTES = 256 * 1024;

    public const int MAX_RULES = 1024;

    public const string BASIC_AUTH = 'Basic-Auth';

    /**
     * @return list<HeaderRule>
     *
     * @throws ConfigFileInvalid
     */
    public static function parse(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw ConfigFileInvalid::tooLarge(self::FILE, self::MAX_BYTES);
        }

        /** @var list<array{path: string, headers: array<string, string>}> $blocks */
        $blocks = [];

        foreach (preg_split('/\R/', $content) ?: [] as $raw) {
            $line = trim($raw);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, '/') || preg_match('#^https?://#i', $line) === 1) {
                if (count($blocks) === self::MAX_RULES) {
                    break;
                }

                $blocks[] = ['path' => $line, 'headers' => []];

                continue;
            }

            $colon = strpos($line, ':');

            if ($colon === false || $blocks === []) {
                continue;
            }

            $name = trim(substr($line, 0, $colon));
            $value = trim(substr($line, $colon + 1));

            if ($name === '') {
                continue;
            }

            $headers = &$blocks[count($blocks) - 1]['headers'];
            $headers[$name] = self::value($name, $value, $headers[$name] ?? null);
            unset($headers);
        }

        return array_values(array_map(static fn (array $block): HeaderRule => new HeaderRule($block['path'], $block['headers']), array_filter($blocks, static fn (array $block): bool => $block['headers'] !== [])));
    }

    /** The value kept for a header: repeated names joined, never a password. */
    public static function value(string $name, string $value, ?string $existing = null): string
    {
        if (strcasecmp($name, self::BASIC_AUTH) === 0) {
            return '';
        }

        return $existing === null || $existing === '' ? $value : $existing.', '.$value;
    }
}
