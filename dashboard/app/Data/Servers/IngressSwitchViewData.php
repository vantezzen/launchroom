<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Data\Ingress\StandbyPortData;
use App\Enums\Servers\ServerIngressMode;
use App\Enums\Servers\SideBySidePlatform;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * The "Switch this server" card of a server installed beside another
 * platform's proxy (D141, App\Queries\ServerIngressSwitchView).
 */
final class IngressSwitchViewData extends Data
{
    /**
     * @param  list<StandbyPortData>  $ports  80 and 443 as the standby edge last reported them (empty until it did)
     */
    public function __construct(
        public ServerIngressMode $status,
        public ?SideBySidePlatform $platform,
        #[DataCollectionOf(StandbyPortData::class)]
        public array $ports,
        /** Both ports free and the edge in standby: Switch now is possible. */
        public bool $portsFree,
        public ?string $lastError,
        public ?string $switchedAt,
        /** Until when the card offers Switch back after a switch. */
        public ?string $switchBackUntil,
        /** Certificates issued for the team's domains, and how many there are. */
        public int $certificatesReady,
        public int $certificatesTotal,
        /** The registered domain with the most hosts when it has more than 40 (Let's Encrypt allows 50 new certificates per week). */
        public ?string $crowdedDomain,
        public int $crowdedHosts,
        /** A DNS provider is set up: certificates are issued before the switch. */
        public bool $dnsProvider,
        /** inactive, worker or manager (Report.host.runtime.swarm); null until reported. */
        public ?string $swarm,
        public bool $canSwitch,
    ) {}
}
