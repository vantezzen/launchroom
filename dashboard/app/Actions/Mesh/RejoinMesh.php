<?php

declare(strict_types=1);

namespace App\Actions\Mesh;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Mesh\MeshCredentialPurpose;
use App\Enums\Mesh\MeshMode;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\InstanceSettings;
use App\Models\Mesh\MeshCredential;
use App\Models\Server;
use App\Services\Mesh\Exceptions\HeadscaleUnavailable;
use App\Services\Mesh\HeadscaleConnection;
use App\Services\Mesh\HeadscaleNode;
use App\Services\Mesh\MeshSecrets;
use App\Services\Mesh\MeshTopology;
use App\Support\Network\MeshMembership;
use Illuminate\Support\Facades\DB;

/**
 * Puts a server that lost its login back into the private network
 * (docs/05 §2): its old entries in Headscale go, its stored address goes
 * (every server's routes, allow-lists and database addresses follow), and it
 * gets a new single-use key the way it got its first one. By itself three
 * times with growing gaps ({@see MeshMembership::GAPS_SECONDS}), then only
 * when someone asks ($actor).
 *
 * With the owner's own Tailscale only someone who asks can do it: the key
 * there is reusable and the old entry is theirs to remove.
 */
final readonly class RejoinMesh
{
    public function __construct(
        private HeadscaleConnection $connection,
        private IssueMeshAuthKey $issueKey,
        private MeshSecrets $secrets,
        private MeshTopology $topology,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @throws DomainRuleViolation when someone asked and it can't be done
     * @throws HeadscaleUnavailable
     */
    public function handle(int $serverId, ?AuditActor $actor = null): bool
    {
        return DB::transaction(function () use ($serverId, $actor): bool {
            // Locked until the key exists: a report that says "connected", a
            // removal or a replacement waits, or was seen here.
            $server = Server::query()->meshMembers()->whereNull('replaced_by_server_id')->whereKey($serverId)->lockForUpdate()->first();
            $settings = InstanceSettings::current();
            $mode = $this->topology->mode($settings);
            $asked = $actor instanceof AuditActor;

            if (! $server instanceof Server || ! $mode instanceof MeshMode || ! ($asked ? MeshMembership::mayAsk($server) : MeshMembership::due($server))) {
                return $asked ? throw DomainRuleViolation::on('mesh', 'This server doesn’t ask for a new login right now. Wait for its next report and try again.') : false;
            }

            if ($mode === MeshMode::OwnTailscale && ! $asked) {
                return $this->leaveToSomeone($server);
            }

            $old = $server->mesh_ip;

            if ($mode === MeshMode::Embedded) {
                $client = $this->connection->client();
                $nodes = array_filter($client->nodes(), static fn (HeadscaleNode $node): bool => $node->id === $server->mesh_node_id
                    || ($node->preAuthKeyId !== null && in_array($node->preAuthKeyId, $server->mesh_auth_key_ids, true)));

                // Nodes here never expire by themselves: someone logged it out on purpose.
                if (! $asked && array_any($nodes, static fn (HeadscaleNode $node): bool => $node->expired)) {
                    return $this->leaveToSomeone($server);
                }

                // Never two entries of one server.
                foreach ($nodes as $node) {
                    $client->deleteNode($node->id);
                }
            }

            $server->forceFill([
                'mesh_ip' => null,
                'mesh_ipv6' => null,
                'mesh_node_id' => null,
                'mesh_rejoin_tries' => $asked ? 1 : $server->mesh_rejoin_tries + 1,
                'mesh_rejoin_at' => now(),
            ])->save();

            if ($mode === MeshMode::Embedded) {
                $this->issueKey->handle($this->connection->client(), $server, $settings);
            } elseif (! $this->secrets->find(MeshSecrets::instanceScope(), MeshCredentialPurpose::TailscaleAuthKey) instanceof MeshCredential) {
                throw DomainRuleViolation::on('mesh', 'There is no key for your Tailscale network. Add one in Settings → Network.');
            }

            NodeStateInvalidated::mesh([$server->id]);
            $this->audit->handle(new AuditEntryData(
                action: AuditAction::MeshRejoinStarted,
                actor: $actor ?? AuditActor::system(),
                teamId: $server->team_id,
                subjectType: 'server',
                subjectId: $server->public_id,
                meta: array_filter(['try' => $server->mesh_rejoin_tries, 'oldAddress' => $old]),
            ));

            return true;
        });
    }

    /** No key by itself: its page asks for "Connect again" right away. */
    private function leaveToSomeone(Server $server): bool
    {
        $server->forceFill(['mesh_rejoin_tries' => count(MeshMembership::GAPS_SECONDS), 'mesh_rejoin_at' => null])->save();

        return false;
    }
}
