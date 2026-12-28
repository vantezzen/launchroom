<?php

declare(strict_types=1);

namespace App\Policies\RemoteAccess;

use App\Enums\ApiAbility;
use App\Enums\EnvironmentKind;
use App\Enums\Permission;
use App\Models\ApiToken;
use App\Models\RemoteAccess\RemoteAccess;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Policies\Concerns\AuthorizesTaskBackedAccess;
use Illuminate\Auth\Access\Response;

/**
 * Temporary remote access (docs/09 R39): the same permission as the
 * matching session tab (`containers.exec` for SSH and volumes,
 * `databases.query` for databases). API tokens are refused, except for
 * databases outside production with the opt-in `databases:connect` (D182).
 */
final class RemoteAccessPolicy
{
    use AuthorizesTaskBackedAccess;

    /**
     * See the password and connection details.
     */
    public function useCredentials(User $user, RemoteAccess $access): bool
    {
        return $this->opener($user, $access);
    }

    /**
     * Open a database with the API token of this request.
     */
    public function connect(User $user, ServiceInstance $instance): Response
    {
        $token = $user->currentApiToken();

        return $token instanceof ApiToken && $instance->removed_at === null
            ? $this->tokenConnects($user, $token, $instance)
            : Response::deny();
    }

    /**
     * Read or end an access through the API: only with the token that
     * opened it, so a token never gets at one opened in the dashboard.
     */
    public function useWithToken(User $user, RemoteAccess $access): bool
    {
        $token = $user->currentApiToken();

        return $token instanceof ApiToken
            && $access->api_token_id === $token->id
            && $access->user_id === $user->id
            && $this->tokenConnects($user, $token, $access->serviceInstance)->allowed();
    }

    /**
     * Whether the token that opened $access still may (every heartbeat).
     */
    public function keepWithToken(User $user, RemoteAccess $access): bool
    {
        $token = ApiToken::query()->ownedBy($user)->whereKey($access->api_token_id)->first();

        return $token instanceof ApiToken && $this->tokenConnects($user, $token, $access->serviceInstance)->allowed();
    }

    private function tokenConnects(User $user, ApiToken $token, ServiceInstance $instance): Response
    {
        $instance->loadMissing('environment');

        return match (true) {
            ! $token->isUsable(), $token->team_id !== $instance->team_id, $user->robot_team_id !== null, ! $token->hasAbility(ApiAbility::DatabasesConnect) => Response::deny(),
            ! $user->roleAllows($instance->team_id, Permission::QueryDatabases) => Response::deny('You need Data access to connect to a database. Ask an owner or admin.'),
            $instance->environment->kind === EnvironmentKind::Production => Response::deny('Production databases can’t be opened with a token. Start Temporary access in the dashboard.'),
            default => Response::allow(),
        };
    }
}
