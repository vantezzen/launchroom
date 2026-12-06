<?php

declare(strict_types=1);

namespace App\Support\Imports;

use SensitiveParameter;

/**
 * A link to a dump file the user pastes for a database launchroom can't
 * reach (Heroku's `pg:backups:url`, docs/25 §4.1): the server downloads it
 * once as a `db_import` `remote_file` source. Checked like launchroomd
 * checks it (daemon/internal/backup/remotefile.go): https, a host, no
 * credentials in it. Plain http only where launchroomd may reach private
 * addresses too (local development). Pure.
 */
final class DumpLink
{
    public const int MAX_BYTES = 4096;

    /** Why $link can't be used, or null. Never repeats the link: it carries access. */
    public static function error(#[SensitiveParameter] string $link, bool $plainHttp = false): ?string
    {
        $parts = strlen($link) > self::MAX_BYTES || preg_match('/[\s\x00-\x1f\x7f]/', $link) === 1 ? false : parse_url($link);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';

        return match (true) {
            ! is_array($parts) || ($parts['host'] ?? '') === '' => 'Paste the whole link, starting with https://.',
            $scheme !== 'https' && (! $plainHttp || $scheme !== 'http') => 'The link has to start with https://.',
            isset($parts['user']) || isset($parts['pass']) => 'The link can’t carry a user name or password. Paste the link the platform printed.',
            default => null,
        };
    }
}
