<?php

declare(strict_types=1);

namespace App\Actions\Moves;

use App\Enums\Moves\ServerMoveScope;
use App\Enums\Moves\ServerMoveStatus;
use App\Models\Moves\ServerMove;
use App\Models\Moves\VolumeTakeover;
use Illuminate\Support\Facades\DB;

/**
 * After launchroom was restored from a backup: that a server was off then
 * says nothing about it now, so nobody's earlier confirmation counts
 * (contract-2 §3.8). A move that needs one asks again.
 */
final readonly class ForgetTakeovers
{
    public function handle(): void
    {
        DB::transaction(static function (): void {
            VolumeTakeover::query()->open()->update(['ended_at' => now()]);

            $moves = ServerMove::query()
                ->where('scope', '!=', ServerMoveScope::Server->value)
                ->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::open()))
                ->whereNotNull('takeover_confirmed_at')
                ->with('items')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($moves as $move) {
                $move->forceFill(['takeover_confirmed_at' => null, 'takeover_confirmed_by' => null]);

                if (! $move->isSwitched()) {
                    $move->forceFill(['release_version' => null, 'released_at' => null]);
                }

                $move->save();
            }
        });
    }
}
