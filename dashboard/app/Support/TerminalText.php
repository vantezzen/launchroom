<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Names people typed, for a terminal: control and formatting characters
 * (colours, cursor moves, reversed text) and line breaks are removed.
 */
final class TerminalText
{
    public static function clean(string $value, int $max = 60): string
    {
        $value = mb_scrub($value);
        $text = trim((string) preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', '', $value));

        return mb_strwidth($text) > $max ? mb_strimwidth($text, 0, $max, '…') : $text;
    }

    /**
     * Rows as aligned columns, two spaces apart.
     *
     * @param  list<string>  $head
     * @param  list<list<string>>  $rows
     * @return list<string>
     */
    public static function table(array $head, array $rows): array
    {
        $all = [$head, ...$rows];
        $widths = [];

        foreach ($all as $row) {
            foreach ($row as $i => $cell) {
                $widths[$i] = max($widths[$i] ?? 0, mb_strwidth($cell));
            }
        }

        return array_map(static function (array $row) use ($widths): string {
            $cells = [];

            foreach ($row as $i => $cell) {
                $cells[] = $cell.str_repeat(' ', ($widths[$i] ?? 0) - mb_strwidth($cell));
            }

            return rtrim(implode('  ', $cells));
        }, $all);
    }
}
