<?php

declare(strict_types=1);

use App\Actions\RemoteAccess\RecordAccessEvents;
use App\Enums\ApiAbility;
use App\Enums\ApiTokenClient;
use App\Enums\AuditAction;
use App\Enums\Permission;
use App\Enums\TeamRole;
use App\Exceptions\DomainRuleViolation;
use App\Models\ApiToken;
use App\Models\AuditEvent;
use App\Models\DaemonTask;
use App\Models\Environment;
use App\Models\Membership;
use App\Models\RemoteAccess\RemoteAccess;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use Tests\Support\Api;
use Tests\Support\Sessions;

/*
| Databases opened with an API token (D182, docs/09 R39): `databases:connect`
| on a person's own token, Data access, never production, and closed when any
| of it stops being true.
*/

beforeEach(function (): void {
    $world = Sessions::world();
    $this->team = $world['team'];
    $this->instance = $world['instance'];
    $this->daemon = $world['daemon'];
    $world['server']->forceFill([
        'daemon_features' => ['consoleSessions', 'dataSessions', 'remoteAccessSsh', 'remoteAccessDatabase'],
        'public_ipv4' => '203.0.113.10',
    ])->save();
    Environment::query()->whereKey($this->instance->environment_id)->update(['kind' => 'persistent']);
    $this->path = "environments/{$this->instance->environment->public_id}/services/{$this->instance->service->public_id}/database-accesses";
});

function dataDeveloper(Team $team, Permission ...$grants): User
{
    $user = memberOf($team, TeamRole::Developer);
    Membership::query()->where('team_id', $team->id)->where('user_id', $user->id)->sole()
        ->forceFill(['permissions' => array_map(static fn (Permission $grant): string => $grant->value, $grants)])->save();

    return $user;
}

/** Whether the server is told to close the access on its next heartbeat. */
function databaseAccessCancelled($test, RemoteAccess $access, array $report = []): bool
{
    $task = DaemonTask::query()->findOrFail($access->daemon_task_id);
    $leased = $test->daemon->send($test, 'POST', '/daemon/v1/tasks/lease', ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 4, 'types' => ['access']])->assertOk()->json('tasks');
    $attempt = $leased[0]['attempt'] ?? $task->refresh()->attempt;

    return (bool) $test->daemon->send($test, 'POST', "/daemon/v1/tasks/{$task->public_id}/heartbeat", array_filter([
        'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskHeartbeat', 'attempt' => $attempt, 'access' => $report === [] ? null : $report,
    ], static fn ($value): bool => $value !== null))->assertOk()->json('cancel');
}

test('a person with Data access opens, reads and ends a database with their token', function (): void {
    $user = dataDeveloper($this->team, Permission::QueryDatabases);
    $token = Api::token($user, $this->team, [ApiAbility::Read, ApiAbility::DatabasesConnect]);

    $opened = Api::call('POST', $this->path, $token, ['allowWrites' => true])->assertCreated();
    $access = RemoteAccess::query()->where('public_id', $opened->json('data.id'))->sole();

    expect($opened->json('data'))->toMatchArray(['status' => 'pending', 'port' => null, 'addresses' => ['203.0.113.10'], 'allowWrites' => true])
        ->and($opened->headers->get('Cache-Control'))->toContain('no-store')
        // Only the caller's own address.
        ->and($access->allow_from)->toBe(['127.0.0.1/32'])
        ->and(AuditEvent::query()->where('action', AuditAction::DatabaseAccessStarted->value)->sole()->meta['token'])->toBe(ApiToken::query()->sole()->public_id);

    expect(databaseAccessCancelled($this, $access, ['port' => 40123, 'activeConnections' => 0, 'database' => 'app', 'certificate' => ['sha256' => str_repeat('ab', 32), 'pem' => "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n"], 'connectionLimit' => 5]))->toBeFalse()
        ->and(Api::get('database-accesses/'.$access->public_id, $token)->assertOk()->json('data'))->toMatchArray(['status' => 'open', 'port' => 40123, 'connectionLimit' => 5, 'password' => $access->fresh()->password]);

    Api::call('DELETE', 'database-accesses/'.$access->public_id, $token)->assertNoContent();
    expect(databaseAccessCancelled($this, $access))->toBeTrue();
});

test('who can’t open one', function (string $case, int $status): void {
    $abilities = ['read', 'databases:connect'];
    $person = dataDeveloper($this->team, Permission::QueryDatabases);

    $token = match ($case) {
        'missing ability' => Api::rawToken($person, $this->team, array_values(array_diff(ApiAbility::values(), ['databases:connect']))),
        'existing full access' => Api::rawToken(memberOf($this->team, TeamRole::Owner), $this->team, array_values(array_diff(ApiAbility::values(), ['databases:connect'])), fullAccess: true),
        'no Data access' => Api::rawToken(dataDeveloper($this->team, Permission::ExecContainers), $this->team, $abilities),
        'viewer with a stale grant' => (function () use ($abilities): string {
            $viewer = memberOf($this->team, TeamRole::Viewer);
            Membership::query()->where('user_id', $viewer->id)->sole()->forceFill(['permissions' => ['databases.query']])->save();

            return Api::rawToken($viewer, $this->team, $abilities);
        })(),
        'other team' => (function () use ($abilities): string {
            $other = Team::factory()->create();

            return Api::rawToken(memberOf($other, TeamRole::Owner), $other, $abilities);
        })(),
        'expired' => Api::rawToken($person, $this->team, $abilities, now()->subMinute()),
        'production' => (function () use ($abilities): string {
            Environment::query()->whereKey($this->instance->environment_id)->update(['kind' => 'production']);

            // Not even an owner.
            return Api::rawToken(memberOf($this->team, TeamRole::Owner), $this->team, $abilities);
        })(),
        'production, full access' => (function () use ($abilities): string {
            Environment::query()->whereKey($this->instance->environment_id)->update(['kind' => 'production']);

            return Api::rawToken(memberOf($this->team, TeamRole::Owner), $this->team, $abilities, fullAccess: true);
        })(),
        'app sign-in', 'app sign-in, full access' => (function () use ($person, $abilities, $case): string {
            $token = Api::rawToken($person, $this->team, $abilities, fullAccess: str_contains($case, 'full'));
            ApiToken::query()->update(['client' => ApiTokenClient::Mcp->value]);

            return $token;
        })(),
        'robot', 'robot, full access' => (function () use ($abilities, $case): string {
            $robot = User::factory()->create(['robot_team_id' => $this->team->id, 'robot_created_by_id' => memberOf($this->team, TeamRole::Owner)->id, 'current_team_id' => $this->team->id]);
            $token = Api::rawToken($robot, $this->team, $abilities, fullAccess: str_contains($case, 'full'));
            ApiToken::query()->update(['client' => ApiTokenClient::Robot->value]);

            return $token;
        })(),
    };

    Api::call('POST', $this->path, $token)->assertStatus($status);
    expect(RemoteAccess::query()->count())->toBe(0);
})->with([
    ['missing ability', 403], ['existing full access', 403], ['no Data access', 403], ['viewer with a stale grant', 403], ['other team', 404], ['expired', 401],
    ['production', 403], ['production, full access', 403], ['app sign-in', 403], ['app sign-in, full access', 403], ['robot', 403], ['robot, full access', 403],
]);

test('the next heartbeat closes it when the token or the person loses it', function (Closure $lose): void {
    $user = dataDeveloper($this->team, Permission::QueryDatabases);
    $token = Api::token($user, $this->team, [ApiAbility::Read, ApiAbility::DatabasesConnect]);
    Api::call('POST', $this->path, $token)->assertCreated();
    $access = RemoteAccess::query()->sole();
    expect(databaseAccessCancelled($this, $access))->toBeFalse();

    $lose($user, $this->instance->environment_id);

    expect(databaseAccessCancelled($this, $access))->toBeTrue();
})->with([
    'revoked' => [fn () => ApiToken::query()->sole()->delete()],
    'expired' => [fn () => ApiToken::query()->update(['expires_at' => now()->subSecond()])],
    'ability gone' => [fn () => ApiToken::query()->update(['abilities' => '["read"]'])],
    'Data access gone' => [fn (User $user) => Membership::query()->where('user_id', $user->id)->update(['permissions' => '[]'])],
    'left the team' => [fn (User $user) => Membership::query()->where('user_id', $user->id)->delete()],
    'now production' => [fn (User $user, int $environment) => Environment::query()->whereKey($environment)->update(['kind' => 'production'])],
]);

test('a token reads and ends only what it opened, and nothing else opens with it', function (): void {
    $owner = memberOf($this->team, TeamRole::Owner);
    [$project, $environment, $service] = Sessions::route($this->instance);
    $dashboard = $this->actingAs($owner)->postJson("/access/p/{$project}/{$environment}/s/{$service}/database", ['allowFrom' => ['198.51.100.7']])->assertCreated()->json('id');

    $token = Api::token($owner, $this->team, [ApiAbility::Read, ApiAbility::DatabasesConnect]);
    Api::get('database-accesses/'.$dashboard, $token)->assertForbidden();
    Api::call('DELETE', 'database-accesses/'.$dashboard, $token)->assertForbidden();

    $id = Api::call('POST', $this->path, $token)->assertCreated()->json('data.id');
    $second = Api::token($owner, $this->team, [ApiAbility::Read, ApiAbility::DatabasesConnect]);
    Api::get('database-accesses/'.$id, $second)->assertForbidden();

    // It never counts as Data access anywhere else.
    $owner->withAccessToken(ApiToken::query()->latest('id')->firstOrFail());
    expect($owner->hasTeamPermission($this->team, Permission::QueryDatabases))->toBeFalse()
        ->and($owner->can('maintainDatabase', $this->instance))->toBeFalse();
});

test('services that aren’t databases are refused', function (): void {
    $token = Api::token(memberOf($this->team, TeamRole::Owner), $this->team, [ApiAbility::Read, ApiAbility::DatabasesConnect]);
    Service::query()->whereKey($this->instance->service_id)->update(['kind' => 'app']);

    Api::call('POST', $this->path, $token)->assertUnprocessable();
});

test('it is opt-in, and not for robots and apps', function (): void {
    expect(ApiAbility::defaults())->not->toContain(ApiAbility::DatabasesConnect)
        ->and(ApiAbility::forAiAgents())->not->toContain(ApiAbility::DatabasesConnect);

    $owner = memberOf($this->team, TeamRole::Owner);
    $this->actingAs($owner)->postJson('/settings/robot-tokens', ['name' => 'ci', 'abilities' => ['read', 'databases:connect'], 'expiresInDays' => 30])->assertInvalid('abilities');

    expect(fn (): string => Api::token(dataDeveloper($this->team), $this->team, [ApiAbility::Read, ApiAbility::DatabasesConnect]))->toThrow(DomainRuleViolation::class);
});

test('only an explicit choice opens databases, with full access too', function (bool $cli, bool $full, bool $chosen, int $status): void {
    $person = dataDeveloper($this->team, Permission::QueryDatabases);
    $choice = ['fullAccess' => $full, 'expiresInDays' => 30, 'abilities' => ['read', 'deploy', ...($chosen ? ['databases:connect'] : [])]];

    if ($cli) {
        $session = Api::call('POST', 'cli/sessions', null, ['clientName' => 'launchroom-cli', 'hostname' => 'laptop', 'version' => '0.1.0'])->json('data');
        $this->actingAs($person)->post('/cli/login', ['code' => $session['userCode']])->assertRedirect();
        $this->actingAs($person)->post("/cli/login/{$session['userCode']}/approve", ['team' => $this->team->public_id, ...$choice])->assertRedirect()->assertSessionHasNoErrors();
        $created = Api::call('POST', 'cli/sessions/token', null, ['deviceCode' => $session['deviceCode']])->assertOk()->json('data');
        [$plain, $abilities] = [$created['token'], $created['abilities']];
    } else {
        $created = $this->actingAs($person)->postJson('/settings/api-tokens', ['name' => 'laptop', ...$choice])->assertCreated()->json();
        [$plain, $abilities] = [$created['plainText'], $created['token']['abilities']];
    }

    expect(in_array('databases:connect', $abilities, true))->toBe($chosen)
        ->and(ApiToken::query()->sole()->full_access)->toBe($full);

    $refused = Api::call('POST', $this->path, $plain)->assertStatus($status);

    if (! $chosen) {
        $refused->assertJsonPath('error.code', 'missing_ability');
    }
})->with([
    'token' => [false], 'CLI sign-in' => [true],
])->with([
    'full access' => [true, false, 403], 'full access, chosen' => [true, true, 201],
    'custom' => [false, false, 403], 'custom, chosen' => [false, true, 201],
]);

test('full access can’t be given databases the person or a robot can’t open', function (): void {
    $body = ['name' => 'x', 'expiresInDays' => 30, 'fullAccess' => true, 'abilities' => ['databases:connect']];

    $this->actingAs(dataDeveloper($this->team))->postJson('/settings/api-tokens', $body)->assertInvalid('abilities');
    $this->actingAs(memberOf($this->team, TeamRole::Owner))->postJson('/settings/robot-tokens', $body)->assertInvalid('abilities');
    expect(ApiToken::query()->count())->toBe(0);
});

test('five databases per person with a token, counted apart from the dashboard', function (): void {
    $owner = memberOf($this->team, TeamRole::Owner);
    Server::query()->where('team_id', $this->team->id)->update(['daemon_features' => json_encode(['remoteAccessDatabase', 'accessRate'])]);
    [$project, $environment, $service] = Sessions::route($this->instance);
    $dashboard = fn (User $user) => $this->actingAs($user)->postJson("/access/p/{$project}/{$environment}/s/{$service}/database", ['allowFrom' => ['198.51.100.7']]);

    // Two tokens of one person share the five.
    $tokens = [Api::token($owner, $this->team, [ApiAbility::DatabasesConnect]), Api::token($owner, $this->team, [ApiAbility::DatabasesConnect])];

    foreach (range(1, 5) as $n) {
        Api::call('POST', $this->path, $tokens[$n % 2])->assertCreated();
    }

    expect(Api::call('POST', $this->path, $tokens[0])->assertConflict()->json('error.message'))->toContain('five databases');

    // The dashboard still has its two, and not one more.
    $dashboard($owner)->assertCreated();
    $dashboard($owner)->assertCreated();
    $dashboard($owner)->assertConflict();

    // Someone else has their own five, up to the server's six.
    $other = memberOf($this->team, TeamRole::Owner);
    $token = Api::token($other, $this->team, [ApiAbility::DatabasesConnect]);
    Api::call('POST', $this->path, $token)->assertCreated();
    expect(Api::call('POST', $this->path, $token)->assertConflict()->json('error.message'))->toContain('the most temporary accesses it allows');
    $dashboard($other)->assertCreated();
});

test('dashboard accesses never use up those of launchroom run', function (): void {
    $owner = memberOf($this->team, TeamRole::Owner);
    [$project, $environment, $service] = Sessions::route($this->instance);

    foreach ([1, 2] as $_) {
        $this->actingAs($owner)->postJson("/access/p/{$project}/{$environment}/s/{$service}/database", ['allowFrom' => ['198.51.100.7']])->assertCreated();
    }

    Api::call('POST', $this->path, Api::token($owner, $this->team, [ApiAbility::DatabasesConnect]))->assertCreated();
});

test('only an access opened with a token asks for the higher rate, and only a server that knows it', function (): void {
    $owner = memberOf($this->team, TeamRole::Owner);
    $token = Api::token($owner, $this->team, [ApiAbility::DatabasesConnect]);
    [$project, $environment, $service] = Sessions::route($this->instance);
    $spec = static fn (): array => (array) DaemonTask::query()->latest('id')->firstOrFail()->spec;

    Api::call('POST', $this->path, $token)->assertCreated()->assertJsonPath('data.connectionsPerMinute', 20)->assertJsonPath('data.connectionLimit', 10);
    expect($spec())->not->toHaveKeys(['viaToken', 'connectionsPerMinute']);

    Server::query()->where('team_id', $this->team->id)->update(['daemon_features' => json_encode(['remoteAccessDatabase', 'accessRate'])]);
    $id = Api::call('POST', $this->path, $token)->assertCreated()->assertJsonPath('data.connectionsPerMinute', 300)->json('data.id');
    expect($spec())->toMatchArray(['viaToken' => true, 'connectionsPerMinute' => 300]);
    Api::get('database-accesses/'.$id, $token)->assertJsonPath('data.connectionsPerMinute', 300);

    $this->actingAs($owner)->postJson("/access/p/{$project}/{$environment}/s/{$service}/database", ['allowFrom' => ['198.51.100.7']])->assertCreated();
    expect($spec())->not->toHaveKeys(['viaToken', 'connectionsPerMinute']);
});

test('counted connections are one audit entry with their number', function (): void {
    $owner = memberOf($this->team, TeamRole::Owner);
    $id = Api::call('POST', $this->path, Api::token($owner, $this->team, [ApiAbility::DatabasesConnect]))->assertCreated()->json('data.id');
    $access = RemoteAccess::query()->where('public_id', $id)->sole();

    resolve(RecordAccessEvents::class)->handle($access, [
        ['type' => 'connected', 'remote' => '127.0.0.1', 'method' => 'password', 'channel' => 'database', 'count' => 25, 'at' => now()->toIso8601String()],
    ]);

    expect($access->refresh()->connections)->toBe(25)
        ->and(AuditEvent::query()->where('action', AuditAction::AccessConnected->value)->sole()->meta['count'])->toBe(25);
});
