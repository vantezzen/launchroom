<?php

declare(strict_types=1);

namespace App\Services\Transfers;

use App\Drivers\DatabaseEngines\DumpImport;
use App\Exceptions\DomainRuleViolation;
use SensitiveParameter;

/**
 * A database connection URL to import from (docs/14 §12.3); a Redis URL's
 * query (`ssl_cert_reqs=none` skips certificate checks) is kept for
 * launchroomd. Checked by
 * grammar here and again by launchroomd; it is sealed to the target server
 * at once and never stored readable. Only {@see self::label()} (no user, no
 * password) is kept for display.
 */
final readonly class SourceUrl
{
    private function __construct(
        #[SensitiveParameter]
        public string $url,
        public string $label,
        public string $host,
    ) {}

    /**
     * @throws DomainRuleViolation
     */
    public static function parse(#[SensitiveParameter] string $url, DumpImport $import): self
    {
        $url = trim($url);
        $schemes = $import->urlSchemes;
        $example = $import->urlExample;

        if ($schemes === []) {
            throw DomainRuleViolation::on('sourceUrl', "{$import->engine->label()} imports take a dump file, not a URL.");
        }

        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            throw DomainRuleViolation::on('sourceUrl', "Paste a connection URL like {$example}.");
        }

        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';

        if (! is_array($parts) || ! in_array($scheme, $schemes, true)) {
            throw DomainRuleViolation::on('sourceUrl', "This database takes a URL that starts with {$schemes[0]}://, like {$example}.");
        }

        $host = strtolower($parts['host'] ?? '');

        if ($host === '' || preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?)$/', $host) !== 1) {
            throw DomainRuleViolation::on('sourceUrl', 'The URL needs a host name or address.');
        }

        $database = trim($parts['path'] ?? '', '/');
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        // Redis and Valkey: an optional database index; every database is copied.
        if (! $import->urlNeedsDatabase) {
            if ($database !== '' && preg_match('/^[0-9]{1,5}$/', $database) !== 1) {
                throw DomainRuleViolation::on('sourceUrl', "A Redis URL ends with the host and port, or a database number, like {$example}.");
            }

            return new self($url, "{$scheme}://{$host}{$port}", $host);
        }

        if ($database === '' || preg_match('/^[A-Za-z0-9_.$-]{1,63}$/', $database) !== 1) {
            throw DomainRuleViolation::on('sourceUrl', "Add the database name at the end of the URL, like {$example}.");
        }

        return new self($url, "{$scheme}://{$host}{$port}/{$database}", $host);
    }
}
