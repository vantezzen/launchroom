<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

use InvalidArgumentException;

/**
 * A repository config file launchroom can't read (too large, not valid
 * syntax). The message is one sentence for the user and never quotes the
 * file's content.
 */
final class ConfigFileInvalid extends InvalidArgumentException
{
    public static function tooLarge(string $file, int $bytes): self
    {
        return new self("{$file} is larger than ".intdiv($bytes, 1024).' KB, so launchroom doesn’t read it.');
    }

    public static function syntax(string $file, ?int $line = null): self
    {
        return new self($line === null ? "{$file} isn’t valid, so launchroom doesn’t read it." : "{$file} isn’t valid (line {$line}), so launchroom doesn’t read it.");
    }
}
