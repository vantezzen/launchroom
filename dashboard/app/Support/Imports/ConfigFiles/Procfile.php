<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * A Heroku `Procfile` (https://devcenter.heroku.com/articles/procfile):
 * one `<process type>: <command>` per line. `web` serves HTTP, `release`
 * runs before each release, every other type is a background process.
 * Blank lines and `#` comments are skipped; a line that isn't a process
 * is counted in `ignored`. Pure; ≤ 64 KiB, ≤ 100 process types, commands
 * ≤ 4096 characters.
 */
final readonly class Procfile
{
    public const string FILE = 'Procfile';

    public const int MAX_BYTES = 65536;

    public const int MAX_PROCESSES = 100;

    public const int MAX_COMMAND = 4096;

    /**
     * @param  array<string, string>  $processes  type => command, in file order (a repeated type: the last line wins)
     * @param  list<int>  $ignored  line numbers that aren't a process
     */
    public function __construct(
        public array $processes = [],
        public array $ignored = [],
    ) {}

    /**
     * @throws ConfigFileInvalid
     */
    public static function parse(string $text): self
    {
        if (strlen($text) > self::MAX_BYTES) {
            throw ConfigFileInvalid::tooLarge(self::FILE, self::MAX_BYTES);
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            throw ConfigFileInvalid::syntax(self::FILE);
        }

        $processes = [];
        $ignored = [];

        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $index => $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/^([A-Za-z0-9_-]{1,63})\s*:\s*(.+)$/', $line, $m) !== 1 || mb_strlen($m[2]) > self::MAX_COMMAND
                || (! isset($processes[$m[1]]) && count($processes) >= self::MAX_PROCESSES)) {
                $ignored[] = $index + 1;

                continue;
            }

            $processes[$m[1]] = trim($m[2]);
        }

        return new self($processes, $ignored);
    }

    public function web(): ?string
    {
        return $this->processes['web'] ?? null;
    }

    public function release(): ?string
    {
        return $this->processes['release'] ?? null;
    }

    public function command(string $type): ?string
    {
        return $this->processes[$type] ?? null;
    }
}
