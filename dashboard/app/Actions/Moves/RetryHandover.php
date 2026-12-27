<?php

declare(strict_types=1);

namespace App\Actions\Moves;

use App\Exceptions\DomainRuleViolation;
use App\Models\Moves\ServerMove;
use Illuminate\Support\Facades\DB;

/** Looks for the disk again after its take-over was refused or didn't finish (D170). */
final readonly class RetryHandover
{
    public function __construct(
        private AdvanceServerMoves $advance,
    ) {}

    public function handle(ServerMove $move): ServerMove
    {
        DB::transaction(function () use ($move): void {
            $move = ServerMove::query()->whereKey($move->id)->lockForUpdate()->firstOrFail();

            if (! $move->status->isAdvancing() || $move->error === null || $move->storage_task_id === null) {
                throw DomainRuleViolation::conflict('There is nothing to try again.');
            }

            $move->forceFill(['error' => null, 'storage_task_id' => null, 'found_at' => null])->save();
        });

        $this->advance->handle($move->id);

        return $move->refresh();
    }
}
