<?php

declare(strict_types=1);

namespace App\Support\Protocol;

use App\Support\Network\IpClassifier;

/**
 * Where a network storage may be (D170, docs/03 §14.7), as launchroomd's own
 * checks (daemon/internal/state/netstorage.go). A name is only checked for
 * its form here: the server resolves it and judges every answer itself.
 */
final class NfsAddress
{
    public const int PORT = 2049;

    /** The filesystem type of every share launchroom mounts. */
    public const string FILESYSTEM = 'nfs4';

    /** What someone typed as the server sends it: lowercase, no brackets, an address in its shortest form. */
    public static function host(string $typed): string
    {
        $host = strtolower(trim($typed));

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        $packed = IpClassifier::isIp($host) ? inet_pton($host) : false;

        if ($packed !== false) {
            return (string) inet_ntop($packed);
        }

        return str_ends_with($host, '.') ? substr($host, 0, -1) : $host;
    }

    public static function path(string $typed): string
    {
        $path = trim($typed);

        return $path === '/' ? $path : rtrim($path, '/');
    }

    /** An address or a name a server accepts at all; a refused address isn't one. */
    public static function validHost(string $host): bool
    {
        return self::wellFormed($host) && ! self::refused($host);
    }

    /** A canonical address, or a DNS name whose last label isn't a number. */
    public static function wellFormed(string $host): bool
    {
        if ($host === '' || strlen($host) > Limits::NFS_HOST_BYTES || preg_match(Grammar::NFS_HOST, $host) !== 1) {
            return false;
        }

        if (IpClassifier::isIp($host)) {
            return self::host($host) === $host;
        }

        $labels = explode('.', $host);

        return ! str_contains($host, ':') && ! ctype_digit($labels[count($labels) - 1]);
    }

    /** An address no server may use for storage: its own, link-local, metadata, multicast or reserved. */
    public static function refused(string $host): bool
    {
        return self::in($host, Grammar::REFUSED_STORAGE_ADDRESSES);
    }

    /** The range of private networks like Tailscale, launchroom's own included. */
    public static function mesh(string $host): bool
    {
        return self::in($host, Grammar::MESH_STORAGE_ADDRESSES);
    }

    /** An address anyone could reach: not refused, not private, not a private network's. */
    public static function isPublic(string $host): bool
    {
        return IpClassifier::isIp($host) && ! self::refused($host) && ! self::mesh($host) && ! self::in($host, Grammar::PRIVATE_STORAGE_ADDRESSES);
    }

    public static function validPath(string $path): bool
    {
        return strlen($path) <= Limits::NFS_EXPORT_PATH_BYTES
            && preg_match(Grammar::NFS_EXPORT_PATH, $path) === 1
            && array_intersect(explode('/', $path), ['.', '..']) === [];
    }

    /** "nas.example.com:/volume1/apps", with the port when it isn't the usual one. */
    public static function label(string $host, int $port, string $path): string
    {
        $host = str_contains($host, ':') ? "[{$host}]" : $host;

        return $host.($port === self::PORT ? '' : ":{$port}").":{$path}";
    }

    /**
     * @param  list<string>  $ranges
     */
    private static function in(string $host, array $ranges): bool
    {
        return IpClassifier::isIp($host) && array_any($ranges, static fn (string $range): bool => IpClassifier::inCidr($host, $range));
    }
}
