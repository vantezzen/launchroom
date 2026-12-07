<?php

declare(strict_types=1);

namespace App\Actions\Servers\Ingress;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Ingress\IngressReportData;
use App\Data\Ingress\StandbyPortData;
use App\Enums\AuditAction;
use App\Enums\Servers\ServerIngressMode;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Server;
use App\Models\ServerIngressSwitch;
use Illuminate\Support\Facades\DB;

/**
 * "Switch now" (D141, docs/05 §4.2): a server in standby beside another
 * proxy takes ports 80 and 443. Only once its standby edge reported both
 * ports free: the owner stopped the old proxy in the old platform (launchroom
 * never does). The edge loads :80/:443 with its next NodeState; the signed
 * check (VerifyIngressSwitch) then decides between public and standby.
 */
final readonly class SwitchServerIngress
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Server $server, AuditActor $actor): ServerIngressSwitch
    {
        return DB::transaction(function () use ($server, $actor): ServerIngressSwitch {
            $switch = ServerIngressSwitch::query()->where('server_id', $server->id)->lockForUpdate()->first();

            if (! $switch instanceof ServerIngressSwitch) {
                throw DomainRuleViolation::conflict('This server isn’t running beside another proxy.');
            }

            if ($switch->status !== ServerIngressMode::Standby) {
                throw DomainRuleViolation::conflict($switch->status === ServerIngressMode::Switching
                    ? 'This server is already switching.'
                    : 'This server already serves ports 80 and 443.');
            }

            $this->assertPortsFree($server->refresh()->ingress_status);
            $switch->transitionTo(ServerIngressMode::Switching);

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ServerIngressSwitched,
                actor: $actor,
                teamId: $server->team_id,
                subjectType: 'server',
                subjectId: $server->public_id,
                meta: ['platform' => $switch->platform?->value],
            ));

            NodeStateInvalidated::servers([$server->id]);

            return $switch;
        });
    }

    private function assertPortsFree(?IngressReportData $status): void
    {
        if ($status?->mode !== 'standby' || $status->state !== 'applied' || $status->standbyPorts === null) {
            throw DomainRuleViolation::conflict('This server hasn’t reported its ports yet. Try again in a minute.');
        }

        foreach ([80, 443] as $port) {
            $entry = $status->standbyPort($port);

            if (! $entry instanceof StandbyPortData || ! $entry->free) {
                $holder = $entry->process ?? 'another program';

                throw DomainRuleViolation::conflict("Port {$port} is still in use by {$holder}. Stop the old proxy first, then switch.");
            }
        }
    }
}
