<?php

declare(strict_types=1);

namespace App\Actions\Servers\Ingress;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Servers\ServerIngressMode;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Server;
use App\Models\ServerIngressSwitch;
use Illuminate\Support\Facades\DB;

/**
 * "Switch back" (D141): the edge returns to its loopback ports within one
 * pass, so the owner can start the old proxy again. The old platform was
 * never changed by launchroom, so this is a full rollback. Also cancels a
 * switch that is still being checked.
 */
final readonly class SwitchServerIngressBack
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Server $server, AuditActor $actor): ServerIngressSwitch
    {
        return DB::transaction(function () use ($server, $actor): ServerIngressSwitch {
            $switch = ServerIngressSwitch::query()->where('server_id', $server->id)->lockForUpdate()->first();

            if (! $switch instanceof ServerIngressSwitch || $switch->status === ServerIngressMode::Standby) {
                throw DomainRuleViolation::conflict('This server already runs beside the other proxy.');
            }

            $from = $switch->status;
            $switch->transitionTo(ServerIngressMode::Standby);

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ServerIngressSwitchedBack,
                actor: $actor,
                teamId: $server->team_id,
                subjectType: 'server',
                subjectId: $server->public_id,
                meta: ['from' => $from->value, 'platform' => $switch->platform?->value],
            ));

            NodeStateInvalidated::servers([$server->id]);

            return $switch;
        });
    }
}
