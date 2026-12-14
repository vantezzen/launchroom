<?php

declare(strict_types=1);

namespace App\Services\Transfers;

use App\Drivers\DatabaseEngines\DumpImport;
use App\Enums\DatabaseEngine;

/**
 * Recognises an uploaded file from its first bytes (docs/14 §12.3), so the
 * dashboard can say what it is and refuse a wrong or too new dump before
 * anything starts. launchroomd reads the file again itself and is the one
 * that decides; this is early feedback with the same rules.
 *
 * Databases: gzip is looked through; `PGDMP` (pg_dump -Fc, versions from its
 * header), pg_dump plain SQL (`-- Dumped from database version`), mysqldump /
 * mariadb-dump SQL (`-- Server version`), mongodump archives (magic
 * 0x8199e26d, `server_version` in the header), Redis/Valkey RDB files
 * (`REDIS` + four digits, Valkey 9's `VALKEY` + digits; the `redis-ver` or
 * `valkey-ver` aux field names the server). Volumes: tar (optionally
 * gzipped) and zip, with the first entry names.
 */
final class FileSniffer
{
    /** How much of a compressed file is inflated to look at it. */
    private const int INFLATE_LIMIT = 4 * 1024 * 1024;

    /** How much of a text dump is read (launchroomd's sniffBytes). */
    private const int TEXT_LIMIT = 1024 * 1024;

    /** SQL that starts with a statement after comments (launchroomd's reSQLStart). */
    /** MariaDB's UCA 14.0 collations (its default since 11.5): MySQL has none of them. */
    private const string MARIADB_ONLY = '~\b(?:utf8mb[34]|ucs2|utf16|utf32)_uca1400_~i';

    private const string SQL_START = '~^(?:\s++|--[^\n]*+\n|/\*.*?\*/)*+(?:SET|CREATE|INSERT|BEGIN|START|DROP|ALTER|COPY|SELECT|LOCK|USE)\b~is';

    public function database(string $head): SniffResult
    {
        $compressed = $this->isGzip($head);
        $bytes = $compressed ? $this->inflate($head) : $head;

        if ($bytes === '') {
            return SniffResult::unrecognised();
        }

        if (str_starts_with($bytes, 'PGDMP')) {
            return $this->postgresCustom($bytes, $compressed);
        }

        if (str_starts_with($bytes, 'REDIS') || str_starts_with($bytes, 'VALKEY')) {
            return $this->rdb($bytes, $compressed);
        }

        if (str_starts_with($bytes, "\x6d\xe2\x99\x81")) {
            return new SniffResult('mongodb_archive', $compressed, 'mongodb', $this->mongoServerVersion($bytes));
        }

        if (strlen($bytes) >= 512 && substr($bytes, 257, 5) === 'ustar') {
            return $this->meilisearchDump($bytes, $compressed);
        }

        $text = substr($bytes, 0, self::TEXT_LIMIT);

        if (str_contains($text, "\0") || ! mb_check_encoding($this->trimTornRune($text), 'UTF-8')) {
            return SniffResult::unrecognised();
        }

        if (str_contains($text, '-- PostgreSQL database cluster dump')) {
            return SniffResult::unrecognised('This is a pg_dumpall file with every database and role. Dump one database with pg_dump instead.');
        }

        if (str_contains($text, '-- PostgreSQL database dump') || str_contains($text, '-- Dumped from database version')) {
            return new SniffResult(
                'postgres_sql',
                $compressed,
                'postgres',
                self::match('/^-- Dumped from database version ([0-9][0-9A-Za-z.]*)/m', $text),
                self::match('/^-- Dumped by pg_dump version ([0-9][0-9A-Za-z.]*)/m', $text),
            );
        }

        $mariaHeader = str_contains($text, '-- MariaDB dump') || str_starts_with($text, '/*M!999999');

        if ($mariaHeader || str_contains($text, '-- MySQL dump')) {
            $server = self::match('/^-- Server version\s+([0-9][0-9A-Za-z.+_~-]*)/m', $text);
            // The server made the data (mariadb-dump also dumps MySQL
            // servers); the tool's header only when the server isn't named.
            $family = ($server === null ? $mariaHeader : stripos($server, 'mariadb') !== false) ? 'mariadb' : 'mysql';
            $version = $server === null ? null : self::match('/^([0-9]+(?:\.[0-9]+){0,2})/', $server);

            return new SniffResult('mysql_sql', $compressed, $family, $version, mariaDbOnly: preg_match(self::MARIADB_ONLY, $text) === 1);
        }

        // No dump tool's header: launchroomd imports it as SQL of the target engine.
        if (preg_match(self::SQL_START, $text) === 1) {
            return new SniffResult(null, $compressed, generic: true);
        }

        return SniffResult::unrecognised();
    }

    /**
     * @param  string|null  $tail  the last chunk (zip central directory)
     */
    public function archive(string $head, ?string $tail = null): SniffResult
    {
        if (str_starts_with($head, "PK\x03\x04") || str_starts_with($head, "PK\x05\x06")) {
            [$entries, $complete] = $tail === null ? [[], false] : $this->zipEntries($tail);

            return new SniffResult('zip', entries: $entries, entriesComplete: $complete);
        }

        $compressed = $this->isGzip($head);
        $bytes = $compressed ? $this->inflate($head) : $head;

        if (strlen($bytes) >= 512 && substr($bytes, 257, 5) === 'ustar') {
            [$entries, $complete] = $this->tarEntries($bytes);

            return new SniffResult('tar', $compressed, entries: $entries, entriesComplete: $complete);
        }

        return SniffResult::unrecognised();
    }

    /**
     * Whether the target can import $result, and why not. Version rules
     * (docs/14 §12.3): a dump from the same or an older major version
     * imports; a newer one is refused naming both.
     */
    public static function refusal(SniffResult $result, DumpImport $import, string $targetVersion, string $serviceName): ?string
    {
        if ($result->refusal !== null) {
            return $result->refusal;
        }

        $label = $import->engine->label();

        if ($result->generic) {
            return $import->sqlFormat === null ? "This is a SQL file, but {$serviceName} is {$label}." : null;
        }

        if ($result->format === null) {
            return 'launchroom couldn’t recognise this file. Supported: pg_dump -Fc or plain SQL (.sql, .sql.gz), mysqldump SQL, mongodump --archive, Redis or Valkey RDB files, Meilisearch dumps.';
        }

        if (! in_array($result->format, $import->formats, true)) {
            return "This is a {$result->detail()}, but {$serviceName} is {$label}.";
        }

        // RDB files: launchroomd decides per key type whether the target
        // can load them (it can take a newer file whose keys it knows).
        if (! $import->versionChecked) {
            return null;
        }

        // MySQL and MariaDB are different engines (D135): a MySQL dump never
        // goes into MariaDB; a MariaDB dump goes into MySQL with a warning
        // unless it uses what only MariaDB has. Their versions don't compare.
        if ($result->family === 'mysql' && $import->engine === DatabaseEngine::MariaDb) {
            return "This dump comes from {$result->sourceVersionLabel(true)}, but {$serviceName} is MariaDB. Import it into a MySQL database, or dump the data from MariaDB.";
        }

        if ($result->family === 'mariadb' && $import->engine === DatabaseEngine::MySql && $result->mariaDbOnly) {
            return "This dump comes from {$result->sourceVersionLabel(true)} and uses collations MySQL doesn’t have (utf8mb4_uca1400_ai_ci). Import it into a MariaDB database.";
        }

        if ($result->family !== null && $result->family !== $import->engine->value) {
            return null;
        }

        $newer = static fn (?string $version): bool => $version !== null && version_compare($import->major($version), $import->major($targetVersion), '>');

        if ($newer($result->serverVersion)) {
            return "This dump comes from {$label} {$result->serverVersion}, but {$serviceName} runs {$label} {$targetVersion}. Pick ".$import->major((string) $result->serverVersion).' or newer for the database, or dump the data with an older tool.';
        }

        if ($import->dumpTool !== null && $newer($result->toolVersion)) {
            return "This dump was made with {$import->dumpTool} {$result->toolVersion}, but {$serviceName} runs {$label} {$targetVersion}. Dump it with {$import->dumpTool} {$targetVersion} or older, or pick a newer version for the database.";
        }

        return null;
    }

    private function u16(string $bytes, int $offset): int
    {
        return new BinaryReader($bytes, $offset)->int(2, false) ?? 0;
    }

    private function u32(string $bytes, int $offset): int
    {
        return new BinaryReader($bytes, $offset)->int(4, false) ?? 0;
    }

    private function isGzip(string $bytes): bool
    {
        return str_starts_with($bytes, "\x1f\x8b");
    }

    /**
     * Inflates the start of a gzip stream (a truncated stream is fine).
     */
    private function inflate(string $bytes): string
    {
        $context = inflate_init(ZLIB_ENCODING_GZIP);

        if ($context === false) {
            return '';
        }

        $out = '';

        foreach (str_split($bytes, 65536) as $piece) {
            $part = @inflate_add($context, $piece, ZLIB_SYNC_FLUSH);

            if ($part === false) {
                break;
            }

            $out .= $part;

            if (strlen($out) >= self::INFLATE_LIMIT) {
                break;
            }
        }

        return $out;
    }

    /** Drops a UTF-8 sequence cut off at the end of the read prefix. */
    private function trimTornRune(string $text): string
    {
        for ($i = 0; $i < 3 && $text !== '' && ! mb_check_encoding($text, 'UTF-8'); $i++) {
            $text = substr($text, 0, -1);
        }

        return $text;
    }

    private static function match(string $pattern, string $text): ?string
    {
        return preg_match($pattern, $text, $m) === 1 ? $m[1] : null;
    }

    /**
     * pg_dump's custom-format header (pg_backup_archiver.c ReadHead): the
     * source server's and pg_dump's version strings (archive 1.10+).
     */
    private function postgresCustom(string $bytes, bool $compressed): SniffResult
    {
        $reader = new BinaryReader($bytes, 5);
        $major = $reader->byte();
        $minor = $reader->byte();
        $revision = ($major > 1 || ($major === 1 && $minor > 0)) ? $reader->byte() : 0;
        $version = ($major * 256 + $minor) * 256 + $revision;
        $v = static fn (int $a, int $b): int => ($a * 256 + $b) * 256;
        $intSize = $reader->byte();

        if ($intSize === null || $intSize < 1 || $intSize > 8) {
            return new SniffResult('postgres_custom', $compressed, 'postgres');
        }

        if ($version >= $v(1, 7)) {
            $reader->byte(); // offSize
        }

        $reader->byte(); // format

        if ($version >= $v(1, 15)) {
            $reader->byte();
        } elseif ($version >= $v(1, 4)) {
            $reader->int($intSize, true);
        } elseif ($version >= $v(1, 2)) {
            $reader->byte();
        }

        $remote = null;
        $dump = null;

        if ($version >= $v(1, 4)) {
            for ($i = 0; $i < 7; $i++) {
                $reader->int($intSize, true);
            }

            $reader->str($intSize); // database name
        }

        if ($version >= $v(1, 10)) {
            $remote = $reader->str($intSize);
            $dump = $reader->str($intSize);
        }

        $clean = static fn (?string $s): ?string => $s === null ? null : self::match('/^([0-9]+(?:\.[0-9]+)*)/', $s);

        return new SniffResult('postgres_custom', $compressed, 'postgres', $clean($remote), $clean($dump));
    }

    /**
     * An RDB file's header (launchroomd's sniffRDB): `REDIS` + four digits
     * (`VALKEY` + digits from Valkey 9), then aux fields; `redis-ver` or
     * `valkey-ver` names the server. A header without digits is no RDB file.
     */
    private function rdb(string $bytes, bool $compressed): SniffResult
    {
        if (preg_match('/^(?:REDIS([0-9]{4})|VALKEY([0-9]{3,4}))/', $bytes, $m) !== 1) {
            return SniffResult::unrecognised();
        }

        $version = (int) ($m[1] !== '' ? $m[1] : $m[2]);
        $reader = new BinaryReader($bytes, strlen($m[0]));
        $family = null;
        $server = null;

        // Aux fields (opcode 0xFA) come first; anything else ends them.
        for ($i = 0; $i < 32 && $reader->byte() === 0xFA; $i++) {
            $key = $this->rdbString($reader);
            $value = $this->rdbString($reader);

            if ($key === null || $value === null) {
                break;
            }

            if ($key === 'valkey-ver' || ($key === 'redis-ver' && $family === null)) {
                $family = $key === 'valkey-ver' ? 'valkey' : 'redis';
                $server = self::match('/^([0-9]+(?:\.[0-9]+){0,2})/', $value);
            }
        }

        return new SniffResult('redis_rdb', $compressed, $server === null ? null : $family, $server, rdbVersion: $version);
    }

    /**
     * A length-prefixed RDB string; integer encodings become their decimal
     * text, LZF-compressed strings are skipped (null).
     */
    private function rdbString(BinaryReader $reader): ?string
    {
        $first = $reader->byte();

        if ($first === null) {
            return null;
        }

        if ($first >> 6 === 3) {
            // Integer encodings: little-endian, signed (8, 16 or 32 bits).
            $size = [0 => 1, 1 => 2, 2 => 4][$first & 0x3F] ?? null;
            $raw = $size === null ? null : $reader->bytes($size);

            if ($size === null || $raw === null) {
                return null;
            }

            $value = 0;

            foreach (array_reverse(str_split($raw)) as $byte) {
                $value = ($value << 8) | ord($byte);
            }

            if ($value >= 1 << (8 * $size - 1)) {
                $value -= 1 << (8 * $size);
            }

            return (string) $value;
        }

        $length = match ($first >> 6) {
            0 => $first & 0x3F,
            1 => (($first & 0x3F) << 8) | (int) $reader->byte(),
            default => $first === 0x80 ? $this->bigEndian($reader->bytes(4)) : null,
        };

        return $length === null ? null : $reader->bytes($length);
    }

    private function bigEndian(?string $raw): ?int
    {
        if ($raw === null) {
            return null;
        }

        $value = 0;

        foreach (str_split($raw) as $byte) {
            $value = ($value << 8) | ord($byte);
        }

        return $value;
    }

    /**
     * `server_version` from the BSON header after the archive magic.
     */
    private function mongoServerVersion(string $bytes): ?string
    {
        $reader = new BinaryReader($bytes, 4);
        $length = $reader->int(4, false);

        if ($length === null || $length < 5 || $length > 16384) {
            return null;
        }

        $end = 4 + $length - 1;

        while ($reader->offset() < $end) {
            $type = $reader->byte();
            $name = $reader->cstring();

            if ($type === null || $name === null) {
                return null;
            }

            switch ($type) {
                case 0x02:
                    $value = $reader->bsonString();

                    if ($name === 'server_version') {
                        return $value === null ? null : self::match('/^([0-9]+(?:\.[0-9]+)*)/', $value);
                    }

                    break;
                case 0x10:
                    $reader->skip(4);
                    break;
                case 0x12:
                case 0x01:
                case 0x09:
                    $reader->skip(8);
                    break;
                case 0x08:
                    $reader->skip(1);
                    break;
                default:
                    return null;
            }
        }

        return null;
    }

    /**
     * A Meilisearch dump (D161): a gzipped tar whose first entries are the
     * dump's own files. Its version is in metadata.json, usually the last
     * entry, so it is only read when it is within the inflated start;
     * launchroomd reads the whole file and checks it.
     */
    private function meilisearchDump(string $bytes, bool $compressed): SniffResult
    {
        [$entries] = $this->tarEntries($bytes);
        $names = array_map(static fn (string $name): string => (string) preg_replace('~^\./~', '', $name), $entries);
        $own = ['metadata.json', 'keys.jsonl', 'instance_uid.uuid', 'experimental-features.json', 'network.json', 'webhooks.json', 'tasks/queue.jsonl', 'batches/queue.jsonl'];
        $isDump = array_any($names, static fn (string $name): bool => in_array($name, $own, true) || str_starts_with($name, 'indexes/'));

        if (! $isDump) {
            return SniffResult::unrecognised();
        }

        $version = null;
        $at = strpos($bytes, '{"dumpVersion"');

        if ($at !== false && preg_match('/"dbVersion"\s*:\s*"([0-9]+\.[0-9]+(?:\.[0-9]+)?)"/', substr($bytes, $at, 512), $m) === 1) {
            $version = $m[1];
        }

        return new SniffResult('meilisearch_dump', $compressed, 'meilisearch', $version);
    }

    /**
     * @return array{list<string>, bool}
     */
    private function tarEntries(string $bytes): array
    {
        $entries = [];
        $offset = 0;
        $length = strlen($bytes);

        while ($offset + 512 <= $length && count($entries) < 200) {
            $header = substr($bytes, $offset, 512);

            if (trim($header, "\0") === '') {
                return [$entries, true];
            }

            $name = rtrim(substr($header, 0, 100), "\0");
            $prefix = rtrim(substr($header, 345, 155), "\0");
            $type = $header[156];
            $size = (int) octdec(trim(substr($header, 124, 12), "\0 ") ?: '0');

            if (! in_array($type, ['x', 'g', 'L', 'K'], true)) {
                $entries[] = $prefix === '' ? $name : $prefix.'/'.$name;
            }

            $offset += 512 + (int) ceil($size / 512) * 512;
        }

        return [$entries, false];
    }

    /**
     * Names from the zip central directory (end of the file).
     *
     * @return array{list<string>, bool}
     */
    private function zipEntries(string $tail): array
    {
        $eocd = strrpos($tail, "PK\x05\x06");

        if ($eocd === false || strlen($tail) < $eocd + 22) {
            return [[], false];
        }

        $count = $this->u16($tail, $eocd + 10);
        $size = $this->u32($tail, $eocd + 12);
        $start = $eocd - $size;

        if ($start < 0) {
            return [[], false];
        }

        $entries = [];
        $offset = $start;

        for ($i = 0; $i < $count && count($entries) < 200; $i++) {
            if (substr($tail, $offset, 4) !== "PK\x01\x02") {
                return [$entries, false];
            }

            $nameLength = $this->u16($tail, $offset + 28);
            $extraLength = $this->u16($tail, $offset + 30);
            $commentLength = $this->u16($tail, $offset + 32);
            $entries[] = substr($tail, $offset + 46, $nameLength);
            $offset += 46 + $nameLength + $extraLength + $commentLength;
        }

        return [$entries, count($entries) === $count];
    }
}
