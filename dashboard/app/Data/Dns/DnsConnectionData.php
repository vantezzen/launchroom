<?php

declare(strict_types=1);

namespace App\Data\Dns;

use App\Enums\DnsProvider;
use App\Models\Dns\DnsConnection;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/**
 * A team's DNS connection as Settings → DNS shows it (D156). Whitelisted
 * fields only: never the token (docs/09 R12).
 */
final class DnsConnectionData extends Data
{
    /**
     * @param  list<string>  $zones  the zones the token can edit, by name
     */
    public function __construct(
        public string $id,
        public DnsProvider $provider,
        public array $zones,
        public ?CarbonInterface $verifiedAt,
        public ?string $lastError,
        public ?CarbonInterface $createdAt,
    ) {}

    public static function fromConnection(DnsConnection $connection): self
    {
        return new self(
            $connection->public_id,
            $connection->provider,
            array_map(static fn (DnsZoneData $zone): string => $zone->name, $connection->zoneList()),
            $connection->verified_at,
            $connection->last_error,
            $connection->created_at,
        );
    }
}
