<?php

declare(strict_types=1);

namespace App\Support\Variables;

use SensitiveParameter;

/**
 * Writes `KEY=value` lines that App\Support\Variables\EnvFileParser reads
 * back verbatim: simple values unquoted, everything else double-quoted with
 * the parser's escapes (`\\`, `\"`, `\n`, `\r`, `\t`). Shells source such
 * files too, so a value with `$` or a backtick is single-quoted (literal),
 * or double-quoted with `\$` and `` \` `` escaped when it also holds a
 * single quote or line break. Same rules as the CLI's `env pull`
 * (cli/internal/dotenv, protocol/fixtures/cli/dotenv.json).
 */
final class EnvFileWriter
{
    public static function line(string $key, #[SensitiveParameter] string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_.,:\/@+=%{}-]*$/D', $value) === 1) {
            return "{$key}={$value}";
        }

        if (strpbrk($value, '$`') !== false && strpbrk($value, "'\n\r") === false) {
            return "{$key}='{$value}'";
        }

        return $key.'="'.strtr($value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t', '$' => '\\$', '`' => '\\`']).'"';
    }
}
