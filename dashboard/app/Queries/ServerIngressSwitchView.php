<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Servers\IngressSwitchViewData;
use App\Enums\CertStatus;
use App\Enums\Servers\ServerIngressMode;
use App\Models\Domain;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Models\ServerIngressSwitch;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * The server page's "Switch this server" card (D141, docs/05 §4.2): shown
 * while the server runs beside another proxy, and for a week after a switch
 * (Switch back). Null for every other server.
 */
final readonly class ServerIngressSwitchView
{
    /** Above this many hosts on one registered domain, the switch warns (Let's Encrypt: 50 new certificates per registered domain per week). */
    public const int CROWDED_HOSTS = 40;

    public function for(Server $server, User $user): ?IngressSwitchViewData
    {
        $switch = $server->ingressSwitch()->first();

        if (! $switch instanceof ServerIngressSwitch || ! $switch->visible(now())) {
            return null;
        }

        $status = $server->ingress_status;
        $ports = $status?->mode === 'standby' ? ($status->standbyPorts ?? []) : [];
        $free = $status?->mode === 'standby' && $status->state === 'applied'
            && ($status->standbyPort(80)->free ?? false) && ($status->standbyPort(443)->free ?? false);

        /** @var list<array{hostname: string, cert_status: CertStatus|null}> $domains */
        $domains = Domain::query()->where('team_id', $server->team_id)->get(['hostname', 'cert_status'])
            ->map(static fn (Domain $domain): array => ['hostname' => $domain->hostname, 'cert_status' => $domain->cert_status])
            ->all();
        [$crowded, $hosts] = self::crowdedDomain(array_column($domains, 'hostname'));

        return new IngressSwitchViewData(
            status: $switch->status,
            platform: $switch->platform,
            ports: $ports,
            portsFree: $free,
            lastError: $switch->status === ServerIngressMode::Standby ? $switch->last_error : null,
            switchedAt: $switch->switched_at?->toIso8601ZuluString(),
            switchBackUntil: $switch->status === ServerIngressMode::Public ? $switch->switched_at?->addDays(ServerIngressSwitch::SWITCH_BACK_DAYS)->toIso8601ZuluString() : null,
            certificatesReady: count(array_filter($domains, static fn (array $domain): bool => $domain['cert_status'] === CertStatus::Issued)),
            certificatesTotal: count($domains),
            crowdedDomain: $hosts > self::CROWDED_HOSTS ? $crowded : null,
            crowdedHosts: $hosts > self::CROWDED_HOSTS ? $hosts : 0,
            dnsProvider: InstanceSettings::current()->dns_provider !== null,
            swarm: $server->runtime?->swarm,
            canSwitch: Gate::forUser($user)->allows('switchIngress', $server),
        );
    }

    /**
     * The registered domain with the most hosts. An approximation of the
     * public suffix list: the last two labels, or three under a two-letter
     * country code with a short second level ("shop.example.co.uk").
     *
     * @param  list<string>  $hostnames
     * @return array{string|null, int}
     */
    public static function crowdedDomain(array $hostnames): array
    {
        $counts = [];

        foreach ($hostnames as $hostname) {
            $labels = explode('.', strtolower($hostname));
            $n = count($labels);

            if ($n < 2) {
                continue;
            }

            $take = $n >= 3 && strlen($labels[$n - 1]) === 2 && strlen($labels[$n - 2]) <= 3 ? 3 : 2;
            $registered = implode('.', array_slice($labels, -$take));
            $counts[$registered] = ($counts[$registered] ?? 0) + 1;
        }

        if ($counts === []) {
            return [null, 0];
        }

        arsort($counts);
        $domain = (string) array_key_first($counts);

        return [$domain, $counts[$domain]];
    }
}
