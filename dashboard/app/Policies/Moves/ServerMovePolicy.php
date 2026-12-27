<?php

declare(strict_types=1);

namespace App\Policies\Moves;

use App\Enums\Moves\ServerMoveScope;
use App\Enums\Permission;
use App\Models\Moves\ServerMove;
use App\Models\Moves\ServerMoveItem;
use App\Models\ServiceInstance;
use App\Models\User;

/** A disk belongs to the servers; one service to whoever may move its data (D170). */
final class ServerMovePolicy
{
    public function update(User $user, ServerMove $move): bool
    {
        if ($move->scope !== ServerMoveScope::Service) {
            return $user->hasTeamPermission($move->team_id, Permission::ManageServers);
        }

        $instances = ServiceInstance::query()->whereIn('id', ServerMoveItem::query()->select('service_instance_id')->where('server_move_id', $move->id))->get();

        return $instances->isNotEmpty() && $instances->every(static fn (ServiceInstance $instance): bool => $user->can('moveData', $instance));
    }
}
