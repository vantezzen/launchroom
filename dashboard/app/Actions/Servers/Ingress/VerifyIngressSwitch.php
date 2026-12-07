<?php

declare(strict_types=1);

namespace App\Actions\Servers\Ingress;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Servers\IngressSwitchProbeData;
use App\Enums\AuditAction;
use App\Enums\Servers\ServerIngressMode;
use App\Events\NodeStateInvalidated;
use App\Models\Server;
use App\Models\ServerIngressSwitch;
use App\Services\Http\IngressSwitchProbe;
use Illuminate\Support\Facades\DB;

/**
 * The proof of "Switch now" (D141): the signed reachability check on port
 * 80 and 443 must verify with this server's key. Passed: the server serves
 * 80/443 (public). Failed on the last attempt: back to standby with the
 * reason, so the old proxy can be started again. The request runs outside
 * the transaction; the outcome only lands while the switch is still open.
 */
final readonly class VerifyIngressSwitch
{
    public function __construct(
        private IngressSwitchProbe $probe,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @param  bool  $final  the last attempt: a failure ends the switch
     */
    public function handle(Server $server, bool $final): ?IngressSwitchProbeData
    {
        $open = ServerIngressSwitch::query()->where('server_id', $server->id)->where('status', ServerIngressMode::Switching->value)->exists();

        if (! $open) {
            return null;
        }

        $result = $this->probe->check($server);

        if (! $result->ok && ! $final) {
            return $result;
        }

        DB::transaction(function () use ($server, $result): void {
            $switch = ServerIngressSwitch::query()->where('server_id', $server->id)->lockForUpdate()->first();

            if (! $switch instanceof ServerIngressSwitch || $switch->status !== ServerIngressMode::Switching) {
                return;
            }

            if ($result->ok) {
                $switch->transitionTo(ServerIngressMode::Public);

                return;
            }

            $switch->transitionTo(ServerIngressMode::Standby, $result->error);
            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ServerIngressSwitchBlocked,
                actor: AuditActor::system(),
                teamId: $server->team_id,
                subjectType: 'server',
                subjectId: $server->public_id,
                meta: ['reason' => 'reachability', 'message' => $result->error],
            ));
            NodeStateInvalidated::servers([$server->id]);
        });

        return $result;
    }
}
