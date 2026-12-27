<?php

declare(strict_types=1);

namespace App\Actions\Moves;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Moves\MoveItemStatus;
use App\Enums\Moves\ServerMoveStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Moves\ServerMove;
use App\Models\Moves\ServerMoveItem;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a server move (docs/14 §13.2). Services that already run on the
 * target stay there; one that is being copied goes back to the source,
 * which still has its data as it was when it stopped; the rest never
 * leave. The source stops draining. The control-plane half of
 * Settings → Move launchroom is cancelled from there.
 */
final readonly class CancelServerMove
{
    public function __construct(
        private RecordAuditEvent $audit,
        private AdvanceServerMoves $advance,
    ) {}

    public function handle(ServerMove $move, AuditActor $actor, bool $fromControlPlaneMove = false): ServerMove
    {
        DB::transaction(function () use ($move, $actor, $fromControlPlaneMove): void {
            $move = ServerMove::query()->whereKey($move->id)->with(['source', 'target', 'items'])->lockForUpdate()->firstOrFail();

            if ($move->control_plane && ! $fromControlPlaneMove) {
                throw DomainRuleViolation::conflict('This move is part of moving launchroom: cancel it in Settings → Move launchroom.');
            }

            if (! $move->status->isUnderway()) {
                throw DomainRuleViolation::conflict('This move has ended.');
            }

            if ($move->isSwitched()) {
                $this->close($move);

                return;
            }

            // The disks it brings along are cancelled with it, unless they arrived.
            foreach ($move->children()->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::underway()))->with('items')->lockForUpdate()->get() as $child) {
                if (! $child->isSwitched()) {
                    $child->transitionTo(ServerMoveStatus::Cancelling);
                }
            }

            $move->transitionTo(ServerMoveStatus::Cancelling);

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ServerMoveCancelled,
                actor: $actor,
                teamId: $move->team_id,
                subjectType: 'server',
                subjectId: $move->source->public_id,
                meta: ['move' => $move->public_id, 'stage' => 'requested'],
            ));
        });

        $this->advance->handle($move->id);

        foreach ($move->children()->get() as $child) {
            $this->advance->handle($child->id);
        }

        return $move->refresh();
    }

    /** The data is on the target: what is left are services that didn't start there. */
    private function close(ServerMove $move): void
    {
        if ($move->items->contains(static fn (ServerMoveItem $item): bool => ! $item->status->isSettled() && $item->status !== MoveItemStatus::Failed)) {
            throw DomainRuleViolation::conflict("The data belongs to {$move->target->name} already. To go back, move it again once this is done.");
        }

        $move->transitionTo(ServerMoveStatus::Completed);
    }
}
