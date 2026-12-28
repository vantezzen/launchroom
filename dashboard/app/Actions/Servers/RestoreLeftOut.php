<?php

declare(strict_types=1);

namespace App\Actions\Servers;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\ServerReplacementStatus;
use App\Enums\ServerStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Server;
use App\Models\ServerReplacement;
use App\Models\User;
use App\Queries\ServerReplacementPlan;
use App\Services\Servers\ReplacementRestores;
use Illuminate\Support\Facades\DB;

/**
 * Brings back services that were left out of a replacement (D170, docs/14
 * §19): the same steps for them alone, onto the server that took over.
 */
final readonly class RestoreLeftOut
{
    public function __construct(
        private ServerReplacementPlan $plan,
        private RecordAuditEvent $audit,
        private AdvanceServerReplacements $advance,
        private ReplacementRestores $restores,
    ) {}

    /**
     * @param  array<string, string>  $places
     */
    public function handle(Server $old, ?User $user, AuditActor $actor, array $places = [], bool $confirmed = false): ServerReplacement
    {
        $replacement = DB::transaction(function () use ($old, $user, $actor, $places, $confirmed): ServerReplacement {
            $old = Server::query()->whereKey($old->id)->lockForUpdate()->firstOrFail();
            $new = $old->replaced_by_server_id === null ? null : Server::query()->whereKey($old->replaced_by_server_id)->lockForUpdate()->first();

            if (! $new instanceof Server || $new->status !== ServerStatus::Online) {
                throw DomainRuleViolation::conflict('The server that took over must be online.');
            }

            if (ServerReplacement::query()->where('old_server_id', $old->id)->where('status', ServerReplacementStatus::Running->value)->exists()) {
                throw DomainRuleViolation::conflict("{$old->name} is still being replaced.");
            }

            $plan = array_values(array_filter($this->plan->for($old, $new), static fn (array $entry): bool => $entry['stateful']));
            $restore = ServerReplacementPlan::restorable($plan);
            $step = $this->restores->storage($old, $new, $plan, $restore, $places, $confirmed);

            if ($plan === [] || count($step->later) === count($plan)) {
                throw DomainRuleViolation::on('places', 'Pick a place for at least one service.');
            }

            $this->restores->point($old, $new, $step);
            $replacement = ServerReplacement::query()->create([
                'team_id' => $old->team_id,
                'old_server_id' => $old->id,
                'new_server_id' => $new->id,
                'recovery' => ServerReplacement::query()->where('old_server_id', $old->id)->where('recovery', true)->exists(),
                'created_by' => $user?->id,
                'services' => [],
            ]);
            $services = $this->restores->services($replacement, $plan, $restore, $step, $user);
            $replacement->forceFill(['services' => $services])->save();
            $this->audit->handle(new AuditEntryData(AuditAction::ServerReplaced, $actor, $old->team_id, 'server', $old->public_id, [
                'replacement' => $new->public_id,
                'run' => $replacement->public_id,
                'services' => count($plan) - count($step->later),
                'leftOutBefore' => true,
            ]));

            return $replacement;
        });

        $this->advance->handle($replacement->id);

        return $replacement->refresh();
    }
}
