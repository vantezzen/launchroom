<?php

declare(strict_types=1);

namespace App\Actions\Servers;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Servers\UpdateServerRolesData;
use App\Enums\AuditAction;
use App\Enums\ServerRole;
use App\Enums\Servers\PublicEntryStatus;
use App\Events\NodeStateInvalidated;
use App\Models\Server;
use Illuminate\Support\Facades\DB;

/**
 * The public entry passed its check (D151, docs/05 §4.4): the team's edges
 * the internet can't reach (behind NAT, failed check) stop serving traffic,
 * so their domains, certificates and static sites live on the public
 * server, which reaches their apps over the mesh.
 *
 * - A server with other roles loses `edge` (UpdateServerRoles: audited,
 *   every mesh server re-renders, its Caddy stops). It keeps running and
 *   building; LAN visitors reach its apps through the public server too.
 * - The control-plane server keeps `edge`: its Caddy serves the dashboard
 *   (system route), and it shares the certificate storage with an entry an
 *   instance owner added. It stays out of the DNS records (PublicEdges).
 * - A server whose only role is `edge` keeps it (a server needs a role);
 *   it stays out of the DNS records as well.
 *
 * Idempotent: an entry already moved is left alone.
 */
final readonly class MovePublicEntry
{
    public function __construct(
        private UpdateServerRoles $roles,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @return list<Server> the servers that stopped serving traffic
     */
    public function handle(Server $entry): array
    {
        return DB::transaction(function () use ($entry): array {
            $entry = Server::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if (! in_array($entry->public_entry, [PublicEntryStatus::Checking, PublicEntryStatus::Unreachable], true)
                || ! $entry->hasRole(ServerRole::Edge) || $entry->revoked_at !== null) {
                return [];
            }

            $hidden = Server::query()
                ->where('team_id', $entry->team_id)
                ->whereKeyNot($entry->id)
                ->edges()
                ->where('behind_nat', true)
                ->where('public_reachable', false)
                ->orderBy('id')
                ->get();

            $moved = [];
            $kept = [];

            foreach ($hidden as $server) {
                $others = array_values(array_filter(
                    $server->roles->all(),
                    static fn (ServerRole $role): bool => $role !== ServerRole::Edge && in_array($role, UpdateServerRolesData::editable(), true),
                ));

                if ($server->is_control_plane || $others === []) {
                    $kept[] = $server;

                    continue;
                }

                $moved[] = $this->roles->handle(
                    $server,
                    new UpdateServerRolesData(array_map(static fn (ServerRole $role): string => $role->value, $others)),
                    AuditActor::system(),
                );
            }

            $entry->transitionPublicEntry(PublicEntryStatus::Moved);

            // DNS targets and the domain pages follow the reachable edges;
            // the entry's routes are already there (every edge routes every
            // service of its team).
            NodeStateInvalidated::servers([$entry->id]);

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::PublicEntryMoved,
                actor: AuditActor::system(),
                teamId: $entry->team_id,
                subjectType: 'server',
                subjectId: $entry->public_id,
                meta: [
                    'moved' => array_map(static fn (Server $server): string => $server->public_id, $moved),
                    'kept' => array_map(static fn (Server $server): string => $server->public_id, $kept),
                ],
            ));

            return $moved;
        });
    }
}
