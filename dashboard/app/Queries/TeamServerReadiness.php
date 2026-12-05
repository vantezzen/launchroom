<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Projects\ServerReadinessData;
use App\Enums\ServerStatus;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Whether a team has a server to deploy to (U06): one query for the
 * approved and the waiting servers, and whether the viewer may add one.
 */
final readonly class TeamServerReadiness
{
    public function for(Team $team, User $user): ServerReadinessData
    {
        /** @var array<string, int> $counts */
        $counts = Server::query()
            ->where('team_id', $team->id)
            ->notRevoked()
            ->toBase()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(static fn (mixed $count): int => is_numeric($count) ? (int) $count : 0)
            ->all();

        $approved = array_sum(array_map(
            static fn (ServerStatus $status): int => $counts[$status->value] ?? 0,
            ServerStatus::approved(),
        ));

        return new ServerReadinessData(
            hasServer: $approved > 0,
            waitingForApproval: $counts[ServerStatus::PendingApproval->value] ?? 0,
            canAddServer: Gate::forUser($user)->allows('create', [Server::class, $team]),
        );
    }
}
