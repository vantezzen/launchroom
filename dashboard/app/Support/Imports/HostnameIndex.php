<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Imports\SourceInventory;

/**
 * Every hostname the inventory knows (docs/25 §3.3 step 1): how the
 * source's services and databases reach each other (Dokploy app names,
 * Coolify uuids, `*.railway.internal`, a public proxy's `host:port`), by
 * the ref they mean. A `host:port` entry wins over a bare host, so one
 * proxy host serving many databases on different ports still tells them apart.
 */
final readonly class HostnameIndex
{
    /**
     * @param  array<string, string>  $refs  host or host:port => ref
     */
    private function __construct(private array $refs) {}

    /**
     * Only the production environments, the ones that are imported.
     */
    public static function of(SourceInventory $inventory): self
    {
        $refs = [];

        foreach ($inventory->projects as $project) {
            $environment = $project->production();

            foreach ($environment === null ? [] : [...$environment->services, ...$environment->databases] as $item) {
                foreach ($item->hostnames as $hostname) {
                    $refs[strtolower($hostname)] ??= $item->ref;
                }
            }
        }

        return new self($refs);
    }

    public function find(string $host, ?int $port = null): ?string
    {
        $host = strtolower($host);

        return ($port === null ? null : $this->refs["{$host}:{$port}"] ?? null) ?? $this->refs[$host] ?? null;
    }

    /** A bare value that is a known host, optionally with `:port` (`postgres-main:5432`). */
    public function findHost(string $value): ?string
    {
        if (preg_match('/^([a-z0-9._-]+)(?::([0-9]{1,5}))?$/iD', trim($value), $m) !== 1) {
            return null;
        }

        return $this->find($m[1], isset($m[2]) ? (int) $m[2] : null);
    }
}
