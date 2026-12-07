<?php

declare(strict_types=1);

namespace App\Actions\Servers\Ingress;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Protocol\V1\IngressStatus;
use App\Enums\AuditAction;
use App\Enums\IngressFailureReason;
use App\Enums\Servers\ServerIngressMode;
use App\Events\NodeStateInvalidated;
use App\Jobs\Servers\VerifyIngressSwitchJob;
use App\Models\Server;
use App\Models\ServerIngressSwitch;

/**
 * Follows a switch in progress from the edge's reports (D141): once the
 * edge serves the public config, the signed check runs; when it can't bind
 * a port (the old proxy came back, or never stopped), the switch is blocked
 * and the edge returns to standby, where the standby config kept serving.
 *
 * Runs inside RecordReport's transaction (the server row is locked).
 */
final readonly class ObserveIngressSwitch
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Server $server, IngressStatus $ingress): void
    {
        $switch = ServerIngressSwitch::query()->where('server_id', $server->id)->lockForUpdate()->first();

        if (! $switch instanceof ServerIngressSwitch || $switch->status !== ServerIngressMode::Switching) {
            return;
        }

        if ($ingress->state === 'applied' && $ingress->mode === 'public') {
            dispatch(new VerifyIngressSwitchJob($server->id))->afterCommit();

            return;
        }

        if ($ingress->state === 'failed' && $ingress->reason === IngressFailureReason::PortInUse) {
            $port = is_int($ingress->port) ? $ingress->port : 443;
            $process = is_string($ingress->process) && $ingress->process !== '' ? $ingress->process : 'another program';
            $error = "Port {$port} is still in use by {$process}. Stop the old proxy, then switch again.";

            $switch->transitionTo(ServerIngressMode::Standby, $error);
            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ServerIngressSwitchBlocked,
                actor: AuditActor::system(),
                teamId: $server->team_id,
                subjectType: 'server',
                subjectId: $server->public_id,
                meta: ['reason' => 'port_in_use', 'port' => $port],
            ));
            NodeStateInvalidated::servers([$server->id]);
        }
    }
}
