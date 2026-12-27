<?php

declare(strict_types=1);

namespace App\Actions\Moves;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Moves\ServerMoveScope;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Moves\ServerMove;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A person says that the server a move takes data from is off, after it
 * went offline before it could let go (D170, contract-2 §3.4).
 */
final readonly class ConfirmSourceOff
{
    public function __construct(
        private RecordAuditEvent $audit,
        private AdvanceServerMoves $advance,
    ) {}

    public function handle(ServerMove $move, User $user, AuditActor $actor): ServerMove
    {
        DB::transaction(function () use ($move, $user, $actor): void {
            $move = ServerMove::query()->whereKey($move->id)->with('source')->lockForUpdate()->firstOrFail();

            if ($move->scope === ServerMoveScope::Server || $move->status !== ServerMoveStatus::Running || $move->released_at !== null || $move->takeover_confirmed_at !== null) {
                throw DomainRuleViolation::conflict('There is nothing to confirm here any more.');
            }

            if ($move->source->status === ServerStatus::Online) {
                throw DomainRuleViolation::conflict("{$move->source->name} is online, so it stops the services itself.");
            }

            $move->forceFill(['takeover_confirmed_at' => now(), 'takeover_confirmed_by' => $user->id])->save();
            $this->audit->handle(new AuditEntryData(
                action: AuditAction::StorageTakeoverConfirmed,
                actor: $actor,
                teamId: $move->team_id,
                subjectType: 'server',
                subjectId: $move->source->public_id,
                meta: ['move' => $move->public_id, 'server' => $move->source->public_id, 'confirmedAt' => now()->toIso8601String()],
            ));
        });

        $this->advance->handle($move->id);

        return $move->refresh();
    }
}
