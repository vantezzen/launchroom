<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Data\Imports\ImportServerData;
use App\Enums\Imports\ImportSourceKind;
use App\Models\Imports\ImportRun;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Which of the team's servers is the same machine as an import's source
 * (D142): a Docker host is one of them by construction; a Dokploy,
 * Coolify, CapRover or Portainer panel is when its address resolves to a
 * server's public address. Its data is then copied on that server, without
 * opening anything to the internet.
 */
final readonly class SameHostServers
{
    /** Platforms that run on one of the user's own servers. */
    private const array SELF_HOSTED = [ImportSourceKind::Dokploy, ImportSourceKind::Coolify, ImportSourceKind::CapRover, ImportSourceKind::Portainer];

    /** How long a panel host's addresses are remembered. */
    private const int RESOLVE_TTL = 600;

    public function __construct(private ImportVault $vault) {}

    /**
     * @param  list<ImportServerData>  $servers  the team's servers that run apps
     * @return string|null the server's public id
     */
    public function for(ImportRun $run, array $servers): ?string
    {
        $source = $run->source;
        $kind = ImportSourceKind::tryFrom($run->source_kind);

        if ($source === null || ! $kind instanceof ImportSourceKind) {
            return null;
        }

        if ($kind === ImportSourceKind::DockerHost) {
            try {
                $id = $this->vault->connection($source)->token;
            } catch (Throwable) {
                return null;
            }

            return array_any($servers, static fn (ImportServerData $server): bool => $server->id === $id) ? $id : null;
        }

        if (! in_array($kind, self::SELF_HOSTED, true) || $source->base_url === null) {
            return null;
        }

        $addresses = $this->addresses($source->base_url);

        foreach ($servers as $server) {
            if ($server->publicIp !== null && in_array($this->normalize($server->publicIp), $addresses, true)) {
                return $server->id;
            }
        }

        return null;
    }

    /**
     * The addresses a panel URL's host stands for.
     *
     * @return list<string>
     */
    private function addresses(string $url): array
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return [];
        }

        $host = trim($host, '[]');

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$this->normalize($host)];
        }

        /** @var list<string> $resolved */
        $resolved = Cache::remember('imports:same-host:'.strtolower($host), self::RESOLVE_TTL, static function () use ($host): array {
            $v4 = gethostbynamel($host);

            return $v4 === false ? [] : array_values(array_unique($v4));
        });

        return array_map($this->normalize(...), $resolved);
    }

    /** One spelling per address (IPv6 compressed and lowercase). */
    private function normalize(string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);

        return $packed === false ? strtolower($ip) : (string) inet_ntop($packed);
    }
}
