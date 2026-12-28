<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Environments\CreateEnvironment;
use App\Data\Audit\AuditActor;
use App\Data\Environments\CreateEnvironmentData;
use App\Enums\ApiAbility;
use App\Enums\AuditAction;
use App\Enums\Permission;
use App\Enums\TeamRole;
use App\Enums\VariableType;
use App\Exceptions\DomainRuleViolation;
use App\Models\AuditEvent;
use App\Models\Environment;
use App\Models\Membership;
use App\Models\User;
use App\Models\Variable;
use App\Models\VariableTarget;
use App\Services\Variables\ProductionSecretMarks;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
| `secrets.reveal_non_production` (D182, docs/09 R9): a developer an owner or
| admin gave it reads secrets outside production, on every path that returns
| a value, and never one production uses or used, whatever row it sits in.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->world = DeploymentUi::make();
    $this->staging = resolve(CreateEnvironment::class)->handle($this->world->project, new CreateEnvironmentData('staging'), null, AuditActor::system());
});

function grantSecrets(DeploymentUi $world, User $user): User
{
    Membership::query()->where('team_id', $world->team->id)->where('user_id', $user->id)->sole()
        ->forceFill(['permissions' => [Permission::RevealNonProductionSecrets->value]])->save();

    return $user;
}

function deployStaging(Environment $staging): void
{
    resolve(DeployEnvironment::class)->handle($staging, null, AuditActor::system());
}

/** @return array<string, bool> which paths return the value */
function secretPaths(DeploymentUi $world, User $user, Environment $environment, Variable $variable, string $value): array
{
    $web = ['project' => $world->project->public_id, 'environment' => $environment->public_id];
    $dashboard = test()->actingAs($user)->postJson(route('variables.reveal', [...$web, 'variable' => $variable->public_id]));
    $rows = test()->actingAs($user)->getJson(route('variables.index', [...$web, 'service' => $world->web->public_id]))->assertOk();
    $raw = test()->actingAs($user)->getJson(route('variables.raw', [...$web, 'service' => $world->web->public_id]));
    $row = collect($rows->json('variables'))->firstWhere('id', $variable->public_id);
    $retyped = test()->actingAs($user)->patchJson(route('variables.update', [...$web, 'variable' => $variable->public_id]), ['type' => 'config']);
    Variable::query()->whereKey($variable->id)->update(['type' => 'secret']);

    $token = Api::rawToken($user, $world->team, ApiAbility::values());
    $base = "environments/{$environment->public_id}";
    $env = Api::get("{$base}/services/{$world->web->public_id}/env?secrets=1", $token)->assertOk();
    $list = Api::get("{$base}/services/{$world->web->public_id}/variables", $token)->assertOk();

    // Never in a list, whoever asks.
    foreach ([$rows, $raw, $list] as $response) {
        expect((string) $response->getContent())->not->toContain($value);
    }

    return [
        'dashboard reveal' => $dashboard->json('value') === $value,
        'dashboard button' => $row['canReveal'] ?? false,
        'dashboard retype' => $retyped->isSuccessful(),
        'api value' => Api::get("{$base}/variables/{$variable->public_id}/value", $token)->json('data.value') === $value,
        'api retype' => tap(Api::call('PATCH', "{$base}/variables/{$variable->public_id}", $token, ['type' => 'config'])->isSuccessful(), fn () => Variable::query()->whereKey($variable->id)->update(['type' => 'secret'])),
        'env pull' => in_array($value, (array) $env->json('data.variables'), true),
    ];
}

test('every path × role × grant × environment', function (string $role, bool $granted, bool $production, bool $staging): void {
    $world = $this->world;
    $user = $world->member(TeamRole::from($role));

    if ($granted) {
        // A viewer's or stale grant counts for nothing (Membership::grantedPermissions).
        grantSecrets($world, $user);
    }

    $live = $world->variable('STRIPE_KEY', 'production-value-1', VariableType::Secret);
    $test = $world->variable('STRIPE_KEY', 'staging-value-1', VariableType::Secret, environment: $this->staging);
    $world->deploy();
    deployStaging($this->staging);

    expect(array_unique(array_values(secretPaths($world, $user, $world->production, $live, 'production-value-1'))))->toBe([$production])
        ->and(array_unique(array_values(secretPaths($world, $user, $this->staging, $test, 'staging-value-1'))))->toBe([$staging]);
})->with([
    'owner' => ['owner', false, true, true],
    'admin' => ['admin', false, true, true],
    'developer' => ['developer', false, false, false],
    'developer with the grant' => ['developer', true, false, true],
    'viewer' => ['viewer', false, false, false],
    'viewer with a stale grant' => ['viewer', true, false, false],
]);

test('the env says why secrets are missing', function (): void {
    $world = $this->world;
    $world->variable('STRIPE_KEY', 'staging-value-1', VariableType::Secret, environment: $this->staging);
    $world->variable('SHARED_KEY', 'same-in-both', VariableType::Secret);
    $world->variable('SHARED_KEY', 'same-in-both', VariableType::Secret, environment: $this->staging);
    $world->variable('CALLBACK', 'https://x/?k=${{SHARED_KEY}}', environment: $this->staging);
    deployStaging($this->staging);
    $why = function (User $user, Environment $environment, array $abilities, string $query = '?secrets=1') use ($world): array {
        $data = Api::get("environments/{$environment->public_id}/services/{$world->web->public_id}/env{$query}", Api::rawToken($user, $world->team, $abilities))->assertOk()->json('data');

        return [$data['withheldReason'], $data['withheld']];
    };
    $all = ['read', 'env:read', 'secrets:read'];
    $developer = $world->member(TeamRole::Developer);
    $granted = grantSecrets($world, $world->member(TeamRole::Developer));
    $owner = $world->member(TeamRole::Owner);

    expect($why($developer, $this->staging, $all)[0])->toBe('role')
        ->and($why($developer, $this->staging, ['read', 'env:read'])[0])->toBe('role')
        ->and($why($granted, $this->staging, ['read', 'env:read'])[0])->toBe('token')
        ->and($why($granted, $this->staging, $all, '')[0])->toBe('not_requested')
        ->and($why($granted, $world->production, $all)[0])->toBe('production')
        // Only what production has too, and values that embed it.
        ->and($why($granted, $this->staging, $all))->toBe(['used_in_production', ['CALLBACK', 'SHARED_KEY']])
        ->and($why($owner, $world->production, ['read', 'env:read'])[0])->toBe('token')
        ->and($why($owner, $this->staging, $all))->toBe([null, []]);
});

/** @return Variable the row of KEY that applies to staging */
function stagingRow(DeploymentUi $world, Environment $staging, string $key): Variable
{
    return Variable::query()->where('project_id', $world->project->id)->where('key', $key)
        ->whereHas('targets', fn (Builder $query) => $query->where('environment_id', $staging->id))->sole();
}

test('a production value stays hidden however it got into another environment', function (string $how): void {
    $world = $this->world;
    $developer = grantSecrets($world, $world->member(TeamRole::Developer));
    $live = $world->variable('STRIPE_KEY', 'production-value-1', VariableType::Secret);
    $web = ['project' => $world->project->public_id, 'environment' => $world->production->public_id];
    $staging = $this->staging;

    match ($how) {
        'retargeted' => $this->actingAs($developer)->patchJson(route('variables.update', [...$web, 'variable' => $live->public_id]), ['targets' => [['environmentId' => $staging->public_id]]])->assertSuccessful(),
        'split' => (function () use ($developer, $web, $live, $staging, $world): void {
            $this->actingAs($developer)->patchJson(route('variables.update', [...$web, 'variable' => $live->public_id]), ['targets' => [['environmentId' => $staging->public_id], ['environmentId' => $world->production->public_id]]])->assertSuccessful();
            $this->actingAs($developer)->patchJson(route('variables.update', [...$web, 'variable' => $live->public_id]), ['key' => 'STRIPE_KEY', 'onlyEnvironment' => $staging->public_id])->assertSuccessful();
        })(),
        'copied environment' => $staging = resolve(CreateEnvironment::class)->handle($world->project, new CreateEnvironmentData('copy'), $developer, AuditActor::system()),
        'production changed later' => (function () use ($world, $live, $staging): void {
            $world->variable('STRIPE_KEY', 'production-value-1', VariableType::Secret, environment: $staging);
            $live->delete();
        })(),
        'from before the marks' => (function () use ($world, $live, $staging): void {
            $world->deploy();
            $world->variable('STRIPE_KEY', 'production-value-1', VariableType::Secret, environment: $staging);
            $live->delete();
            DB::table('production_secret_marks')->delete();
            DB::table('projects')->update(['production_secrets_marked_at' => null]);
            app()->forgetScopedInstances();
        })(),
        'after a key rotation' => (function () use ($world, $live, $staging): void {
            $world->variable('STRIPE_KEY', 'production-value-1', VariableType::Secret, environment: $staging);
            $live->delete();
            $this->artisan('launchroom:keys:rotate-project', ['project' => $world->project->public_id, '--prune' => true])->assertSuccessful();
            app()->forgetScopedInstances();
        })(),
    };

    $row = stagingRow($world, $staging, 'STRIPE_KEY');
    deployStaging($staging);
    expect(array_filter(secretPaths($world, $developer, $staging, $row, 'production-value-1')))->toBe([]);

    // A value of its own is readable again.
    $this->actingAs($developer)->patchJson(route('variables.update', ['project' => $world->project->public_id, 'environment' => $staging->public_id, 'variable' => $row->public_id]), ['value' => 'staging-value-2', 'onlyEnvironment' => $staging->public_id])->assertSuccessful();
    deployStaging($staging);
    expect(array_unique(array_values(secretPaths($world, $developer, $staging, stagingRow($world, $staging, 'STRIPE_KEY'), 'staging-value-2'))))->toBe([true]);
})->with(['retargeted', 'split', 'copied environment', 'production changed later', 'from before the marks', 'after a key rotation']);

test('discarding a change does not bring a production value back into view', function (): void {
    $world = $this->world;
    $developer = grantSecrets($world, $world->member(TeamRole::Developer));
    $row = $world->variable('STRIPE_KEY', 'production-value-1', VariableType::Secret);
    VariableTarget::query()->create(['variable_id' => $row->id, 'environment_id' => $this->staging->id]);
    $world->deploy();
    deployStaging($this->staging);
    $row->delete();
    $this->actingAs($developer)->post(route('staged-changes.discard', ['project' => $world->project->public_id, 'environment' => $this->staging->public_id]))->assertRedirect()->assertSessionHasNoErrors();

    expect(array_filter(secretPaths($world, $developer, $this->staging, stagingRow($world, $this->staging, 'STRIPE_KEY'), 'production-value-1')))->toBe([]);
});

test('a key signed with a production secret counts as production’s', function (): void {
    $world = $this->world;
    $developer = grantSecrets($world, $world->member(TeamRole::Developer));
    $secret = str_repeat('k', 40);
    $world->variable('JWT_SECRET', $secret, VariableType::Secret, environment: $this->staging);
    $key = $world->variable('SERVICE_KEY', '${{ jwt("service_role", JWT_SECRET) }}', VariableType::Secret, environment: $this->staging);
    $marks = resolve(ProductionSecretMarks::class);

    expect($marks->outsideProduction($key->fresh()))->toBeTrue();

    // Production starts to use the same signing secret.
    $world->variable('JWT_SECRET', $secret, VariableType::Secret);

    expect($marks->outsideProduction($key->fresh()))->toBeFalse()
        ->and($developer->can('reveal', $key->fresh()))->toBeFalse();
});

test('the password in a URL counts as the secret it is, whichever of the two production uses', function (string $production, string $staging, bool $readable): void {
    $world = $this->world;
    $developer = grantSecrets($world, $world->member(TeamRole::Developer));
    $world->variable('LIVE', $production, VariableType::Secret);
    $row = $world->variable('COPY', $staging, VariableType::Secret, environment: $this->staging);

    expect($developer->can('reveal', $row->fresh()))->toBe($readable);
})->with([
    'its password alone' => ['postgres://shop:production-pw@db.example.com/shop', 'production-pw', false],
    'its encoded password' => ['postgres://shop:p%40ss%2Fword@db.example.com/shop', 'p@ss/word', false],
    'another URL with it' => ['redis://:production-pw@cache.example.com', 'rediss://default:production-pw@other.example.com:6380', false],
    'a URL built from the password' => ['p@ss/word', 'smtps://me:p%40ss%2Fword@smtp.example.com:465', false],
    'a password of its own' => ['postgres://shop:production-pw@db.example.com/shop', 'postgres://shop:staging-pw@db.example.com/shop', true],
]);

test('a URL built from a production secret stays hidden after a key rotation', function (): void {
    $world = $this->world;
    $developer = grantSecrets($world, $world->member(TeamRole::Developer));
    $live = $world->variable('LIVE', 'production-pw', VariableType::Secret);
    $row = $world->variable('COPY', 'smtp://me:production-pw@smtp.example.com:587', VariableType::Secret, environment: $this->staging);
    $live->delete();
    $this->artisan('launchroom:keys:rotate-project', ['project' => $world->project->public_id, '--prune' => true])->assertSuccessful();
    app()->forgetScopedInstances();

    expect($developer->can('reveal', $row->fresh()))->toBeFalse();
});

test('owners and admins give it, it is audited, and tokens follow the person', function (): void {
    $world = $this->world;
    $admin = $world->member(TeamRole::Admin);
    $developer = $world->member(TeamRole::Developer);
    $membership = Membership::query()->where('team_id', $world->team->id)->where('user_id', $developer->id)->sole();
    $uri = '/settings/team/members/'.$membership->public_id.'/permissions';

    expect(fn (): string => Api::token($developer, $world->team, [ApiAbility::Read, ApiAbility::SecretsRead]))->toThrow(DomainRuleViolation::class);

    $this->actingAs($world->member(TeamRole::Developer))->put($uri, ['permissions' => ['secrets.reveal_non_production']])->assertForbidden();
    $this->actingAs($admin)->put($uri, ['permissions' => ['secrets.reveal']])->assertSessionHasErrors('permissions.0');
    $this->actingAs($admin)->put($uri, ['permissions' => ['secrets.reveal_non_production']])->assertSessionHasNoErrors();

    expect(AuditEvent::query()->where('action', AuditAction::MemberPermissionsChanged->value)->sole()->meta['to'])->toBe(['secrets.reveal_non_production'])
        ->and($developer->fresh()->can('revealSecrets', [Variable::class, $world->project]))->toBeFalse();

    $row = $world->variable('STRIPE_KEY', 'staging-value-1', VariableType::Secret, environment: $this->staging);
    $token = Api::token($developer->fresh(), $world->team, [ApiAbility::Read, ApiAbility::EnvRead, ApiAbility::SecretsRead]);
    $value = "environments/{$this->staging->public_id}/variables/{$row->public_id}/value";
    Api::get($value, $token)->assertOk();
    expect(AuditEvent::query()->where('action', AuditAction::SecretRevealed->value)->count())->toBe(1);

    // Taking it away stops the token too.
    $this->actingAs($admin)->put($uri, ['permissions' => []])->assertSessionHasNoErrors();
    Api::get($value, $token)->assertForbidden();
});
