<?php

declare(strict_types=1);

namespace App\Actions\Moves;

use App\Data\Audit\AuditActor;
use App\Data\Moves\StartStorageServerMoveData;
use App\Exceptions\DomainRuleViolation;
use App\Models\Moves\ServerMove;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\User;

/**
 * "Move to another server" for a disk or a service on shared storage (D170,
 * docs/14 §13.8): the data stays where it is.
 */
final readonly class StartStorageServerMove
{
    public function __construct(
        private OpenHandover $open,
        private AdvanceServerMoves $advance,
    ) {}

    public function handle(Storage|ServiceInstance $what, Server $target, StartStorageServerMoveData $input, User $user, AuditActor $actor): ServerMove
    {
        // Everything on a disk stops, so it is confirmed by its name.
        if ($what instanceof Storage && ! hash_equals($what->name, trim((string) $input->confirmation))) {
            throw DomainRuleViolation::on('confirmation', "Type {$what->name} to confirm.");
        }

        $move = $this->open->handle($what, $target, $input->backupFirst, $input->sourceOff, $user, $actor);
        $this->advance->handle($move->id);

        return $move->refresh();
    }
}
