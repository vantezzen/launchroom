<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Servers\MeshOverviewData;
use App\Data\Servers\MeshPeerData;
use App\Data\Servers\MeshReportPeerData;
use App\Data\Servers\ServerMeshData;
use App\Enums\Mesh\MeshMode;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Models\User;
use App\Services\Mesh\MeshTopology;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

/**
 * Mesh views for the servers pages (docs/05 §2, docs/08).
 */
final readonly class ServerMesh
{
    public function __construct(
        private MeshTopology $topology,
        private ServerLinkQuality $quality,
    ) {}

    public function overview(User $user): MeshOverviewData
    {
        $settings = InstanceSettings::current();
        $mode = $this->topology->mode($settings);
        $canManage = Gate::forUser($user)->allows('manageInstance');

        return new MeshOverviewData(
            enabled: $mode instanceof MeshMode,
            mode: $mode,
            builtInAvailable: MeshTopology::embeddedAvailable(),
            canManage: $canManage,
            loginServer: $canManage ? $settings->mesh_login_server : null,
            error: $canManage ? $settings->mesh_error : null,
            errorAt: $canManage ? $settings->mesh_error_at : null,
            enabledAt: $settings->mesh_enabled_at,
        );
    }

    public function controlPlaneIp(): ?string
    {
        $ip = Server::query()->controlPlane()->whereNotNull('mesh_ip')->latest('id')->value('mesh_ip');

        return is_string($ip) ? $ip : null;
    }

    public function summary(Server $server, ?string $controlPlaneIp = null): ServerMeshData
    {
        return ServerMeshData::fromServer($server, $controlPlaneIp ?? $this->controlPlaneIp());
    }

    /**
     * The server's peers, named when they belong to the same team, with the
     * measured link quality to each (docs/05 §2.1).
     *
     * @return list<MeshPeerData>
     */
    public function peers(Server $server): array
    {
        $peers = $server->mesh_status->peers ?? [];

        if ($peers === []) {
            return [];
        }

        $known = Server::query()
            ->whereIn('mesh_ip', array_map(static fn (MeshReportPeerData $peer): string => $peer->ipv4, $peers))
            ->notRevoked()
            ->get(['id', 'public_id', 'team_id', 'name', 'mesh_ip', 'is_control_plane'])
            ->keyBy('mesh_ip');

        $quality = $this->quality->forServer($server);
        $out = [];

        foreach ($peers as $peer) {
            $match = $known->get($peer->ipv4);
            $sameTeam = $match instanceof Server && $match->team_id === $server->team_id;

            $out[] = new MeshPeerData(
                ip: $peer->ipv4,
                serverId: $sameTeam ? $match->public_id : null,
                name: $sameTeam ? $match->name : null,
                isControlPlane: $match instanceof Server && $match->is_control_plane,
                online: $peer->online,
                path: $peer->connection,
                relay: $peer->relay,
                lastHandshake: $peer->lastHandshake !== null ? CarbonImmutable::parse($peer->lastHandshake) : null,
                quality: $match instanceof Server ? ($quality[$match->id] ?? null) : null,
            );
        }

        return $out;
    }

    /**
     * The team's other servers this one has no private-network link to yet
     * (Overview → Server summary): "Not connected to server-2 yet" instead of
     * "No other servers" while two exist. Revoked and pending servers don't
     * count; a server without a private address is never a peer yet.
     *
     * @return list<string>
     */
    public function unconnected(Server $server): array
    {
        $peers = array_map(static fn (MeshReportPeerData $peer): string => $peer->ipv4, $server->mesh_status->peers ?? []);

        return array_values($server->team->servers()
            ->approved()
            ->whereKeyNot($server->id)
            ->orderBy('name')
            ->get(['id', 'name', 'mesh_ip'])
            ->filter(static fn (Server $other): bool => $other->mesh_ip === null || ! in_array($other->mesh_ip, $peers, true))
            ->map(static fn (Server $other): string => $other->name)
            ->all());
    }
}
