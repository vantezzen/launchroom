<?php

declare(strict_types=1);

namespace App\Actions\Moves;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Moves\ServerMoveScope;
use App\Enums\Moves\ServerMoveStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Moves\ServerMove;
use App\Models\Server;
use App\Services\Moves\HandoverPlanner;
use Illuminate\Support\Facades\DB;

/** "Use it here instead": a disk on its way was attached to a third server (D170, contract-2 §3.3). */
final readonly class RedirectHandover
{
    public function __construct(
        private HandoverPlanner $planner,
        private RecordAuditEvent $audit,
        private AdvanceServerMoves $advance,
    ) {}

    public function handle(ServerMove $move, Server $target, AuditActor $actor): ServerMove
    {
        DB::transaction(function () use ($move, $target, $actor): void {
            $move = ServerMove::query()->whereKey($move->id)->with(['storage.owner', 'items'])->lockForUpdate()->firstOrFail();

            if ($move->scope !== ServerMoveScope::Storage || $move->status !== ServerMoveStatus::Running || $move->released_at === null || $move->storage_task_id !== null || $move->storage === null) {
                throw DomainRuleViolation::conflict('This disk can’t go to another server right now.');
            }

            $storage = $move->storage;
            $blockers = $this->planner->redirected($storage, $target, $move);

            if ($blockers !== []) {
                throw DomainRuleViolation::conflict($blockers[0]);
            }

            $before = $move->target->public_id;
            $move->forceFill(['target_server_id' => $target->id])->save();
            $this->audit->handle(new AuditEntryData(AuditAction::ServerMoveStarted, $actor, $move->team_id, 'storage', $storage->public_id, ['move' => $move->public_id, 'target' => $target->public_id, 'insteadOf' => $before]));
        });

        $this->advance->handle($move->id);

        return $move->refresh();
    }
}
