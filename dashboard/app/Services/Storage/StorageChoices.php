<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Storage\StorageChoiceData;
use App\Data\Storage\StoragePlaceData;
use App\Data\Storage\StoragePlanItem;
use App\Data\Storage\StoragePlanItemData;
use App\Data\Storage\StoragePlanRequest;
use App\Enums\ServiceKind;
use App\Enums\Storage\StoragePlanPurpose;
use App\Enums\Storage\StorageSizeSource;
use App\Exceptions\DomainRuleViolation;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;

/**
 * Where a new service can keep its data (D170). Choosing a storage chooses
 * its server; without a choice the first deploy picks a server and the data
 * goes on that server's built-in disk.
 */
final readonly class StorageChoices
{
    public function __construct(
        private StoragePlanner $planner,
    ) {}

    /**
     * @param  Server|null  $on  only this server's: the service has data there already
     * @return list<StorageChoiceData>
     */
    public function for(int $teamId, ServiceKind $kind, ?Server $on = null): array
    {
        $servers = $on instanceof Server ? [$on] : Server::query()->where('team_id', $teamId)->approved()->orderBy('name')->get()->all();
        $out = [];

        foreach ($servers as $server) {
            if (! DeclaredStorages::supported($server)) {
                continue;
            }

            foreach ($this->planner->targets($this->request($server, $kind)) as $target) {
                if ($target->place->key !== StoragePlaceData::OWN) {
                    $out[$target->place->key] ??= new StorageChoiceData($target->place->key, $server->name, $target);
                }
            }
        }

        return array_values($out);
    }

    /**
     * What a volume on the chosen storage is created with. Called inside the
     * transaction that creates it.
     *
     * @return array{storage_id?: int, server_id?: int}
     */
    public function columns(int $teamId, ?string $chosen, ServiceKind $kind, ?int $serverId = null): array
    {
        if ($chosen === null || $chosen === StoragePlaceData::OWN) {
            return [];
        }

        $storage = Storage::query()->where('team_id', $teamId)->where('public_id', $chosen)->with('servers.server')->lockForUpdate()->first();

        if (! $storage instanceof Storage) {
            throw DomainRuleViolation::on('storage', 'Pick a storage of this team.');
        }

        $seen = $serverId === null
            ? $storage->servers->first(static fn (StorageServer $row): bool => $row->isReady()) ?? $storage->servers->first()
            : $storage->seenBy($serverId);

        if (! $seen instanceof StorageServer) {
            throw DomainRuleViolation::on('storage', "This service runs on another server than {$storage->name}. Pick a storage of its server.");
        }

        $server = $seen->server;
        $refused = $this->planner->plan($this->request($server, $kind, $storage->public_id))->refused();

        if ($refused instanceof StoragePlanItemData) {
            throw DomainRuleViolation::on('storage', $refused->refusalText ?? "{$storage->name} can’t be used right now.");
        }

        return ['storage_id' => $storage->id, 'server_id' => $server->id];
    }

    private function request(Server $server, ServiceKind $kind, ?string $chosen = null): StoragePlanRequest
    {
        return new StoragePlanRequest($server, StoragePlanPurpose::NewService, [
            new StoragePlanItem('new', 'new', StorageMovePlan::kind($kind), source: StorageSizeSource::Empty, chosen: $chosen),
        ]);
    }
}
