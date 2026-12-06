<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * The TOML a `netlify.toml` is written in (https://toml.io/en/v1.0.0), as
 * nested PHP arrays: tables, arrays of tables, dotted and quoted keys,
 * basic, literal and multi-line strings, integers, floats, booleans,
 * arrays and inline tables. Dates stay strings. Pure, no dependencies.
 *
 * Errors throw ConfigFileInvalid with the line; the message never quotes
 * the file.
 */
final class NetlifyTomlSyntax
{
    private const int MAX_DEPTH = 32;

    private int $pos = 0;

    private readonly int $length;

    /** @var array<string, mixed> */
    private array $root = [];

    /** @var list<string> the table the next key/value pairs go into */
    private array $table = [];

    /** @var array<string, true> paths of arrays of tables, `a.b` */
    private array $arrayTables = [];

    private function __construct(
        private readonly string $text,
        private readonly string $file,
    ) {
        $this->length = strlen($text);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConfigFileInvalid
     */
    public static function decode(string $text, string $file = 'netlify.toml'): array
    {
        $parser = new self(str_replace("\r\n", "\n", $text), $file);
        $parser->document();

        return $parser->root;
    }

    private function document(): void
    {
        while (true) {
            $this->skipBlank(newlines: true);

            if ($this->pos >= $this->length) {
                return;
            }

            if ($this->text[$this->pos] === '[') {
                $this->header();
            } else {
                $this->pair($this->table);
            }

            $this->endOfLine();
        }
    }

    private function header(): void
    {
        $array = substr($this->text, $this->pos, 2) === '[[';
        $this->pos += $array ? 2 : 1;
        $this->skipBlank();
        $path = $this->key();
        $this->skipBlank();

        if (substr($this->text, $this->pos, $array ? 2 : 1) !== ($array ? ']]' : ']')) {
            $this->fail();
        }

        $this->pos += $array ? 2 : 1;
        $this->table = $path;

        if ($array) {
            $this->arrayTables[implode("\0", $path)] = true;
            $parent = array_slice($path, 0, -1);
            $last = $path[count($path) - 1];
            $container = &$this->resolve($parent);
            $existing = $container[$last] ?? [];

            if (! is_array($existing) || ! array_is_list($existing)) {
                $this->fail();
            }

            $existing[] = [];
            $container[$last] = $existing;

            return;
        }

        $this->resolve($path);
    }

    /**
     * The table at $path, created on the way; a segment that is an array of
     * tables resolves to its last element.
     *
     * @param  list<string>  $path
     * @return array<array-key, mixed>
     */
    private function &resolve(array $path): array
    {
        $node = &$this->root;
        $walked = [];

        foreach ($path as $segment) {
            $walked[] = $segment;

            if (! array_key_exists($segment, $node)) {
                $node[$segment] = [];
            }

            if (! is_array($node[$segment])) {
                $this->fail();
            }

            $node = &$node[$segment];

            if (isset($this->arrayTables[implode("\0", $walked)])) {
                if ($node === []) {
                    $node[] = [];
                }

                $node = &$node[count($node) - 1];

                if (! is_array($node)) {
                    $this->fail();
                }
            }
        }

        return $node;
    }

    /**
     * @param  list<string>  $table
     */
    private function pair(array $table): void
    {
        $key = $this->key();
        $this->skipBlank();

        if (($this->text[$this->pos] ?? '') !== '=') {
            $this->fail();
        }

        $this->pos++;
        $this->skipBlank();
        $value = $this->value(0);
        $node = &$this->resolve([...$table, ...array_slice($key, 0, -1)]);
        $node[$key[count($key) - 1]] = $value;
    }

    /**
     * A dotted key of bare and quoted parts.
     *
     * @return list<string>
     */
    private function key(): array
    {
        $parts = [];

        while (true) {
            $this->skipBlank();
            $char = $this->text[$this->pos] ?? '';

            if ($char === '"') {
                $parts[] = $this->basicString();
            } elseif ($char === "'") {
                $parts[] = $this->literalString();
            } elseif (preg_match('/\G[A-Za-z0-9_-]+/', $this->text, $m, 0, $this->pos) === 1) {
                $parts[] = $m[0];
                $this->pos += strlen($m[0]);
            } else {
                $this->fail();
            }

            $this->skipBlank();

            if (($this->text[$this->pos] ?? '') !== '.') {
                return $parts;
            }

            $this->pos++;
        }
    }

    private function value(int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            $this->fail();
        }

        $char = $this->text[$this->pos] ?? '';

        return match (true) {
            substr($this->text, $this->pos, 3) === '"""' => $this->multiline('"""'),
            substr($this->text, $this->pos, 3) === "'''" => $this->multiline("'''"),
            $char === '"' => $this->basicString(),
            $char === "'" => $this->literalString(),
            $char === '[' => $this->array($depth),
            $char === '{' => $this->inlineTable($depth),
            default => $this->scalar(),
        };
    }

    /**
     * @return list<mixed>
     */
    private function array(int $depth): array
    {
        $this->pos++;
        $items = [];

        while (true) {
            $this->skipBlank(newlines: true);

            if (($this->text[$this->pos] ?? '') === ']') {
                $this->pos++;

                return $items;
            }

            $items[] = $this->value($depth + 1);
            $this->skipBlank(newlines: true);
            $char = $this->text[$this->pos] ?? '';

            if ($char === ',') {
                $this->pos++;
            } elseif ($char !== ']') {
                $this->fail();
            }
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private function inlineTable(int $depth): array
    {
        $this->pos++;
        $table = [];

        while (true) {
            $this->skipBlank();

            if (($this->text[$this->pos] ?? '') === '}') {
                $this->pos++;

                return $table;
            }

            $key = $this->key();
            $this->skipBlank();

            if (($this->text[$this->pos] ?? '') !== '=') {
                $this->fail();
            }

            $this->pos++;
            $this->skipBlank();
            $node = &$table;

            foreach (array_slice($key, 0, -1) as $segment) {
                $node[$segment] ??= [];

                if (! is_array($node[$segment])) {
                    $this->fail();
                }

                $node = &$node[$segment];
            }

            $node[$key[count($key) - 1]] = $this->value($depth + 1);
            unset($node);
            $this->skipBlank();
            $char = $this->text[$this->pos] ?? '';

            if ($char === ',') {
                $this->pos++;
            } elseif ($char !== '}') {
                $this->fail();
            }
        }
    }

    private function basicString(): string
    {
        $this->pos++;
        $out = '';

        while ($this->pos < $this->length) {
            $char = $this->text[$this->pos];

            if ($char === '"') {
                $this->pos++;

                return $out;
            }

            if ($char === "\n") {
                $this->fail();
            }

            if ($char === '\\') {
                $out .= $this->escape();

                continue;
            }

            $out .= $char;
            $this->pos++;
        }

        $this->fail();
    }

    private function literalString(): string
    {
        $end = strpos($this->text, "'", $this->pos + 1);
        $newline = strpos($this->text, "\n", $this->pos + 1);

        if ($end === false || $newline !== false && $newline < $end) {
            $this->fail();
        }

        $value = substr($this->text, $this->pos + 1, $end - $this->pos - 1);
        $this->pos = $end + 1;

        return $value;
    }

    private function multiline(string $quote): string
    {
        $this->pos += 3;

        if (($this->text[$this->pos] ?? '') === "\n") {
            $this->pos++;
        }

        $out = '';

        while ($this->pos < $this->length) {
            if (substr($this->text, $this->pos, 3) === $quote) {
                $this->pos += 3;

                // Up to two quotes right before the closing ones belong to the string.
                while (($this->text[$this->pos] ?? '') === $quote[0]) {
                    $out .= $quote[0];
                    $this->pos++;
                }

                return $out;
            }

            $char = $this->text[$this->pos];

            if ($quote === '"""' && $char === '\\') {
                if (preg_match('/\G\\\\[ \t]*\n\s*/', $this->text, $m, 0, $this->pos) === 1) {
                    $this->pos += strlen($m[0]);

                    continue;
                }

                $out .= $this->escape();

                continue;
            }

            $out .= $char;
            $this->pos++;
        }

        $this->fail();
    }

    private function escape(): string
    {
        $next = $this->text[$this->pos + 1] ?? '';
        $simple = ['b' => "\x08", 't' => "\t", 'n' => "\n", 'f' => "\f", 'r' => "\r", 'e' => "\e", '"' => '"', '\\' => '\\'];

        if (isset($simple[$next])) {
            $this->pos += 2;

            return $simple[$next];
        }

        if (($next === 'u' || $next === 'U') && preg_match($next === 'u' ? '/\G[0-9A-Fa-f]{4}/' : '/\G[0-9A-Fa-f]{8}/', $this->text, $m, 0, $this->pos + 2) === 1) {
            $this->pos += 2 + strlen($m[0]);

            return mb_chr((int) hexdec($m[0]), 'UTF-8');
        }

        $this->fail();
    }

    private function scalar(): int|float|bool|string
    {
        if (preg_match('/\G[^\s,\]\}#]+/', $this->text, $m, 0, $this->pos) !== 1) {
            $this->fail();
        }

        $token = $m[0];

        // A date-time with a space between date and time.
        if (preg_match('/\G\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})?/', $this->text, $dt, 0, $this->pos) === 1) {
            $token = $dt[0];
        }

        $this->pos += strlen($token);
        $plain = str_replace('_', '', $token);

        return match (true) {
            $token === 'true' => true,
            $token === 'false' => false,
            preg_match('/^[+-]?\d+$/', $plain) === 1 => (int) $plain,
            preg_match('/^0x[0-9A-Fa-f]+$/', $plain) === 1 => (int) hexdec(substr($plain, 2)),
            preg_match('/^0o[0-7]+$/', $plain) === 1 => (int) octdec(substr($plain, 2)),
            preg_match('/^0b[01]+$/', $plain) === 1 => (int) bindec(substr($plain, 2)),
            preg_match('/^[+-]?(\d+(\.\d+)?([eE][+-]?\d+)?|inf|nan)$/', $plain) === 1 => (float) $plain,
            preg_match('/^\d{4}-\d{2}-\d{2}|^\d{2}:\d{2}/', $token) === 1 => $token,
            default => $this->fail(),
        };
    }

    private function skipBlank(bool $newlines = false): void
    {
        while ($this->pos < $this->length) {
            $char = $this->text[$this->pos];

            if ($char === ' ' || $char === "\t" || ($newlines && $char === "\n")) {
                $this->pos++;
            } elseif ($char === '#') {
                $end = strpos($this->text, "\n", $this->pos);
                $this->pos = $end === false ? $this->length : ($newlines ? $end + 1 : $end);
            } else {
                return;
            }
        }
    }

    private function endOfLine(): void
    {
        $this->skipBlank();

        if ($this->pos < $this->length && $this->text[$this->pos] !== "\n") {
            $this->fail();
        }
    }

    private function fail(): never
    {
        throw ConfigFileInvalid::syntax($this->file, substr_count($this->text, "\n", 0, min($this->pos, $this->length)) + 1);
    }
}
