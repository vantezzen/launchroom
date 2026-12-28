<?php

declare(strict_types=1);

/**
 * Servers refuse backup destinations over plain http, so saving one is
 * refused too, and one saved before that shows as not working (docs/14 §3).
 */

use App\Actions\Backups\CopyDestinationForInstance;
use App\Actions\Backups\StartBackupRun;
use App\Data\Audit\AuditActor;
use App\Enums\Backups\BackupBlocker;
use App\Enums\Backups\BackupReason;
use App\Enums\Backups\DestinationErrorKind;
use App\Enums\Backups\DestinationStatus;
use App\Enums\TeamRole;
use App\Exceptions\DomainRuleViolation;
use App\Models\Backups\BackupDestination;
use App\Models\Backups\BackupRun;
use App\Models\Team;
use App\Models\User;
use App\Support\Refusal;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Backups;
use Tests\Support\Projects;

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
});

function plainHttpForm(array $overrides = []): array
{
    return [
        'name' => 'NAS',
        'endpoint' => 'http://minio.local:9000',
        'bucket' => 'launchroom-backups',
        'prefix' => 'prod',
        'allowPrivateNetwork' => true,
        'accessKeyId' => 'AKIATESTKEY000001',
        'secretAccessKey' => 'super-secret-access-key-value',
        ...$overrides,
    ];
}

function instanceOwnerOf(Team $team): User
{
    $owner = memberOf($team, TeamRole::Owner);
    $owner->forceFill(['is_instance_owner' => true])->save();

    return $owner;
}

/** A destination saved over plain http before that was refused; its test ran on the control plane and passed. */
function savedOverHttp(?Team $team, User $owner): BackupDestination
{
    $destination = Backups::destination($team, $owner, 'NAS');
    $destination->forceFill(['endpoint' => 'http://minio.local:9000', 'allow_private_network' => true, 'last_error' => null, 'error_kind' => null, 'status' => DestinationStatus::Ok])->save();

    return $destination;
}

test('an instance owner’s override doesn’t allow plain http, for a team or launchroom itself', function (string $scope): void {
    $owner = instanceOwnerOf(Team::factory()->create());

    $this->actingAs($owner)
        ->postJson(route('backups.destinations.store'), plainHttpForm(['scope' => $scope]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['endpoint' => BackupDestination::NEEDS_HTTPS]);

    expect(BackupDestination::query()->count())->toBe(0);
})->with(['team', 'instance']);

test('an existing plain http destination is refused at the endpoint when saved and can be corrected', function (): void {
    $team = Team::factory()->create();
    $owner = instanceOwnerOf($team);
    $destination = savedOverHttp($team, $owner);

    $this->actingAs($owner)
        ->put(route('backups.destinations.update', $destination), plainHttpForm(['name' => 'Renamed', 'accessKeyId' => '', 'secretAccessKey' => '']))
        ->assertSessionHasErrors(['endpoint' => BackupDestination::NEEDS_HTTPS]);
    expect($destination->refresh()->name)->toBe('NAS');

    $this->actingAs($owner)
        ->put(route('backups.destinations.update', $destination), plainHttpForm(['endpoint' => 'https://minio.local:9000', 'accessKeyId' => '', 'secretAccessKey' => '']))
        ->assertSessionHasNoErrors();
    expect($destination->refresh()->endpoint)->toBe('https://minio.local:9000')
        ->and($destination->serversRefuse())->toBeFalse();
});

test('an existing plain http destination shows as not working, and its backups say why', function (): void {
    [$team, , , $instance] = Backups::runningPostgres();
    $owner = instanceOwnerOf($team);
    $destination = savedOverHttp($team, $owner);

    $this->actingAs($owner)->get(route('backups.index'))->assertOk()->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('page.storage.destinations.0.status', DestinationStatus::Failing->value)
        ->where('page.storage.destinations.0.errorKind', DestinationErrorKind::NeedsHttps->value)
        ->where('page.storage.destinations.0.updateUrl', route('backups.destinations.update', $destination))
        ->where('page.groups', static fn ($groups): bool => in_array(BackupBlocker::StorageNeedsHttps->value, data_get($groups, '*.items.*.backUp.disabled.code'), true)
            && data_get(collect($groups)->flatMap(static fn ($group) => data_get($group, 'items'))->firstWhere('kind', 'database'), 'nextRunAt') === null));

    $refusal = resolve(StartBackupRun::class)->handle($instance, null, BackupReason::Manual, $owner, AuditActor::user($owner));

    expect($refusal)->toBeInstanceOf(Refusal::class)
        ->and($refusal->message)->toContain('NAS uses plain http')
        ->and(BackupRun::query()->count())->toBe(0);
});

test('testing an existing plain http destination reports the cause', function (): void {
    $team = Team::factory()->create();
    $owner = instanceOwnerOf($team);
    $destination = savedOverHttp($team, $owner);

    $this->actingAs($owner)->post(route('backups.destinations.test', $destination))->assertRedirect();

    expect($destination->refresh()->status)->toBe(DestinationStatus::Failing)
        ->and($destination->error_kind)->toBe(DestinationErrorKind::NeedsHttps);
});

test('launchroom’s own destination isn’t copied from a plain http one', function (): void {
    $team = Team::factory()->create();
    $owner = instanceOwnerOf($team);

    expect(fn () => resolve(CopyDestinationForInstance::class)->handle(savedOverHttp($team, $owner), $owner, AuditActor::user($owner)))
        ->toThrow(DomainRuleViolation::class, 'uses plain http');
    expect(BackupDestination::forInstance())->toBeNull();
});

test('local development may use its own S3 server over plain http, and no other host', function (): void {
    config(['launchroom.backups.insecure_hosts' => ['versitygw']]);
    $owner = instanceOwnerOf(Team::factory()->create());

    $this->actingAs($owner)->post(route('backups.destinations.store'), plainHttpForm(['endpoint' => 'http://versitygw:7070']))->assertSessionHasNoErrors();
    $this->actingAs($owner)->post(route('backups.destinations.store'), plainHttpForm(['prefix' => 'other']))->assertSessionHasErrors('endpoint');
});

test('only APP_ENV=local allows plain http hosts', function (string $environment, array $hosts): void {
    $env = $_ENV;
    $server = $_SERVER;
    $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = $environment;

    try {
        expect((require config_path('launchroom.php'))['backups']['insecure_hosts'])->toBe($hosts);
    } finally {
        $_ENV = $env;
        $_SERVER = $server;
    }
})->with([
    'local' => ['local', ['versitygw']],
    'installed' => ['production', []],
]);
