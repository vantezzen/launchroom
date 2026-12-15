<?php

declare(strict_types=1);

namespace App\Services\Realtime;

use App\Models\Server;
use App\Services\Instance\DashboardOrigin;
use App\Support\Origin;
use Illuminate\Support\Collection;
use Laravel\Reverb\Application;
use Laravel\Reverb\ConfigApplicationProvider;
use Throwable;

/**
 * Reverb's apps from config/reverb.php, with `allowed_origins` filled in
 * from the dashboard's own hosts (docs/05 §4, FRONTEND-2): the canonical,
 * install-time and earlier origins, a domain being verified, loopback (the
 * SSH tunnel) and the control-plane URLs servers report, which launchroomd
 * sends as its Origin. Other websites can't make their visitors' browsers
 * hold connections open. The hosts are read at most once a minute: Reverb
 * is one long-running process, and a dashboard domain switch must not need
 * a restart.
 */
final class ReverbApplications extends ConfigApplicationProvider
{
    private const int TTL_SECONDS = 60;

    /** @var list<string> */
    private array $hosts = [];

    private int $loadedAt = 0;

    /**
     * @param  Collection<array-key, mixed>  $applications
     */
    public function __construct(
        Collection $applications,
        private readonly DashboardOrigin $origin,
    ) {
        parent::__construct($applications);
    }

    public function find(string $key, mixed $value): Application
    {
        $app = parent::find($key, $value);
        $configured = $app->allowedOrigins();

        if (in_array('*', $configured, true)) {
            return $app;
        }

        return new Application(
            $app->id(),
            $app->key(),
            $app->secret(),
            $app->pingInterval(),
            $app->activityTimeout(),
            array_values(array_unique([...$configured, ...$this->hosts()])),
            $app->maxMessageSize(),
            $app->maxConnections(),
            $app->acceptClientEventsFrom(),
            $app->rateLimiting(),
            $app->options() ?? [],
        );
    }

    /**
     * @return list<string>
     */
    public function hosts(): array
    {
        if ($this->loadedAt !== 0 && time() - $this->loadedAt < self::TTL_SECONDS) {
            return $this->hosts;
        }

        $this->origin->refresh();
        $urls = $this->origin->knownOrigins();
        $hosts = ['localhost', '127.0.0.1', '[::1]'];

        try {
            $pending = $this->origin->pendingHost();
            $hosts[] = is_string($pending) ? $pending : '';

            foreach (Server::query()->notRevoked()->whereNotNull('daemon_control_plane')->get(['id', 'daemon_control_plane']) as $server) {
                $urls[] = $server->daemon_control_plane->configured ?? '';
                $urls[] = $server->daemon_control_plane->adopted ?? '';
            }
        } catch (Throwable) {
            // Without the database: the configured origins only.
        }

        foreach ($urls as $url) {
            $normalized = $url === '' ? null : Origin::normalize($url);
            $hosts[] = $normalized === null ? '' : (string) parse_url($normalized, PHP_URL_HOST);
        }

        $this->hosts = array_values(array_unique(array_filter($hosts, static fn (string $host): bool => $host !== '' && ! str_contains($host, '*'))));
        $this->loadedAt = time();

        return $this->hosts;
    }
}
