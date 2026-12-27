<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Storage\NetworkAddress;
use App\Data\Storage\NetworkAddressInput;
use App\Enums\DaemonFeature;
use App\Enums\Servers\CapabilityState;
use App\Enums\Servers\RuntimeCapability;
use App\Enums\ServerStatus;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageSetupRefusal;
use App\Enums\Storage\StorageStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Support\Protocol\NfsAddress;
use App\Support\Storage\StorageWords;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The rules for network storage launchroom mounts itself (D170, docs/09
 * §6.7): which server can, which address may be asked, and how often. The
 * server checks the address again on every answer of its resolver.
 */
final class NetworkStorages
{
    /** Tries that found nothing per team and hour, so the form is no way to look for machines. */
    private const int MAX_MISSES = 30;

    /** Refusals that say something about what is at an address. */
    private const array MISSES = [StorageSetupRefusal::Unreachable, StorageSetupRefusal::Denied, StorageSetupRefusal::Version, StorageSetupRefusal::Address];

    /** Why $server can't mount network storage, as what to do; null when it can. */
    public static function unavailable(Server $server): ?string
    {
        return match (true) {
            ! DeclaredStorages::supported($server) => StorageWords::unavailableHint($server->name, $server->storage_unavailable),
            ! $server->supportsDaemonFeature(DaemonFeature::NetworkStorage), ! $server->supportsDaemonFeature(DaemonFeature::StorageClaims) => "Update {$server->name} to use network storage",
            default => null,
        };
    }

    /** launchroom's firewall is off on the server, so its apps can reach the storage themselves. */
    public static function firewallOff(Server $server): bool
    {
        return $server->runtime?->capability(RuntimeCapability::Firewall) === CapabilityState::Unavailable;
    }

    /** The address a storage at $address sees $server with; null when launchroom can't know it. */
    public static function seenAs(Server $server, string $address): ?string
    {
        return NfsAddress::isPublic($address) ? (str_contains($address, ':') ? $server->public_ipv6 : $server->public_ipv4) : null;
    }

    /**
     * Storages a server stops reaching once it joins launchroom's private
     * network, which uses the same range of addresses (docs/05 §2).
     *
     * @return list<string> their names
     */
    public static function lostInPrivateNetwork(?int $teamId = null): array
    {
        return array_values(StorageServer::query()
            ->where('kind', StorageKind::Nfs)
            ->whereHas('server', static fn (Builder $server) => $server->whereNull('mesh_ip')->notRevoked())
            ->whereHas('storage', static fn (Builder $storage) => $storage->where('status', StorageStatus::Ready)->when($teamId !== null, static fn ($of) => $of->where('team_id', $teamId)))
            ->with('storage')
            ->get()
            ->filter(static fn (StorageServer $row): bool => NfsAddress::mesh((string) $row->storage->host) || NfsAddress::mesh((string) $row->address))
            ->map(static fn (StorageServer $row): string => $row->storage->name)
            ->unique()
            ->all());
    }

    /**
     * @throws DomainRuleViolation when it can't mount network storage right now
     */
    public function assertCan(Server $server): void
    {
        $why = self::unavailable($server);

        if ($why !== null) {
            throw DomainRuleViolation::conflict("{$why}.");
        }

        if ($server->status !== ServerStatus::Online) {
            throw DomainRuleViolation::conflict("{$server->name} is offline. Try again once it is back.");
        }
    }

    /**
     * What was typed as an address the server accepts. A name is only checked
     * for its form: the server resolves it.
     *
     * @throws DomainRuleViolation on `host` or `path`
     */
    public function address(Server $server, NetworkAddressInput $input): NetworkAddress
    {
        $host = NfsAddress::host($input->host);
        $path = NfsAddress::path($input->path);

        if (! NfsAddress::wellFormed($host)) {
            throw DomainRuleViolation::on('host', 'Enter an address like 192.168.1.20 or a name like nas.example.com.');
        }

        if (str_ends_with($host, '.local')) {
            throw DomainRuleViolation::on('host', 'Servers can’t look up names that end in .local. Use the storage’s address instead.');
        }

        if (NfsAddress::refused($host) || (NfsAddress::mesh($host) && $server->mesh_ip !== null)) {
            throw DomainRuleViolation::on('host', StorageWords::networkRefusal(StorageSetupRefusal::Address, $host, $input->port, $server->name, $host));
        }

        if (! NfsAddress::validPath($path)) {
            throw DomainRuleViolation::on('path', 'Enter the folder as your network storage shares it, like /volume1/apps. It can have letters, numbers, dots, dashes and underscores.');
        }

        return new NetworkAddress($host, $path, $input->port, $input->version);
    }

    /**
     * @throws DomainRuleViolation when a storage of the team is there already
     */
    public function assertFree(int $teamId, NetworkAddress $address, ?Storage $except = null): void
    {
        $taken = Storage::query()
            ->current()
            ->where('team_id', $teamId)
            ->where('host', $address->host)
            ->where('port', $address->port)
            ->where('export_path', $address->path)
            ->when($except instanceof Storage, static fn ($query) => $query->whereKeyNot($except?->id))
            ->first();

        if ($taken instanceof Storage) {
            throw DomainRuleViolation::on('path', "{$taken->name} already uses this folder. To use it on another server too, connect the server on its page.");
        }
    }

    /**
     * @throws DomainRuleViolation after too many tries that found nothing
     */
    public function assertAllowed(int $teamId): void
    {
        if (RateLimiter::tooManyAttempts($this->key($teamId), self::MAX_MISSES)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($this->key($teamId)) / 60));

            throw DomainRuleViolation::conflict("Too many tries didn’t find network storage. Try again in {$minutes} ".($minutes === 1 ? 'minute.' : 'minutes.'));
        }
    }

    public function record(int $teamId, ?StorageSetupRefusal $refusal): void
    {
        if (in_array($refusal, self::MISSES, true)) {
            RateLimiter::hit($this->key($teamId), 3600);
        }
    }

    private function key(int $teamId): string
    {
        return "network-storage:{$teamId}";
    }
}
