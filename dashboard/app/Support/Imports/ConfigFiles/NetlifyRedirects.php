<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * Parses Netlify's `_redirects` file
 * (https://docs.netlify.com/manage/routing/redirects/overview/): one rule
 * per line, `from [query=:param …] to [status][!] [conditions …]`,
 * `#` comments. A rule without a status is a 301; `!` forces it. Pure;
 * lines that aren't rules are skipped. Limits: 256 KB, 1024 rules.
 */
final class NetlifyRedirects
{
    public const string FILE = '_redirects';

    public const int MAX_BYTES = 256 * 1024;

    public const int MAX_RULES = 1024;

    /**
     * @return list<PathRule>
     *
     * @throws ConfigFileInvalid
     */
    public static function parse(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw ConfigFileInvalid::tooLarge(self::FILE, self::MAX_BYTES);
        }

        $rules = [];

        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            $line = trim((string) preg_replace('/(^|\s)#.*$/', '', $line));

            if ($line === '') {
                continue;
            }

            $rule = self::line(preg_split('/\s+/', $line) ?: []);

            if ($rule instanceof PathRule) {
                $rules[] = $rule;

                if (count($rules) === self::MAX_RULES) {
                    break;
                }
            }
        }

        return $rules;
    }

    /**
     * @param  list<string>  $tokens
     */
    private static function line(array $tokens): ?PathRule
    {
        $from = array_shift($tokens);

        if ($from === null || (! str_starts_with($from, '/') && preg_match('#^https?://#i', $from) !== 1)) {
            return null;
        }

        $query = false;

        while ($tokens !== [] && str_contains($tokens[0], '=') && ! str_starts_with($tokens[0], '/') && preg_match('#^https?://#i', $tokens[0]) !== 1) {
            array_shift($tokens);
            $query = true;
        }

        $to = array_shift($tokens);

        if ($to === null) {
            return null;
        }

        $status = 301;
        $force = false;

        if ($tokens !== [] && preg_match('/^(\d{3})(!?)$/', $tokens[0], $m) === 1) {
            array_shift($tokens);
            $status = (int) $m[1];
            $force = $m[2] === '!';
        }

        return new PathRule($from, $to, $status, $force, $query || $tokens !== []);
    }
}
