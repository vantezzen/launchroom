<?php

declare(strict_types=1);

use App\Actions\Daemons\CompleteTask;
use App\Actions\Daemons\LeaseTasks;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Deployments\RedeployService;
use App\Actions\Deployments\RollbackDeployment;
use App\Actions\Security\EvaluateSecurityFindings;
use App\Actions\Security\FinishSecurityPatches;
use App\Actions\Security\StartSecurityUpdates;
use App\Actions\Services\CreateService;
use App\Data\Audit\AuditActor;
use App\Data\Protocol\V1\LeaseRequest;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Services\CreateServiceData;
use App\Enums\Alerts\AlertRule;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\Security\AutoFixState;
use App\Enums\Security\SecurityFindingStatus;
use App\Enums\Security\SecurityPatchStatus;
use App\Enums\ServerRole;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Events\DeploymentStatusChanged;
use App\Listeners\Alerts\RaiseDeployFailedAlerts;
use App\Models\Alerts\Alert;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\Security\SecurityFinding;
use App\Models\Security\SecurityPatch;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Queries\DeploymentDetailView;
use App\Queries\Security\SecurityPatchList;
use App\Services\Security\InventoryTasks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Support\Alerts;
use Tests\Support\GitFixtures;
use Tests\Support\Projects;
use Tests\Support\Security;

/*
| Security updates at build time (D140, docs/04 §15): a fixable finding
| starts a pending patch within a minute and one rebuild of the live
| version an hour at most, never next to a deployment that runs, never for
| previews or with the switch off; the build's results close the rows
| (after probation); a rollback or a failure stops automatic retries until
| a newer fix or a deploy of the user; every deploy carries the list.
*/

const SU_SHA = '4015b57a143aec5156fd1444a017a32137a3fd0f';
const SU_ADVISORY = 'GHSA-mwcw-c2x4-8c55';

beforeEach(function (): void {
    Projects::useTestKek();
    Security::fakeDns();
    Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
    config(['launchroom.git.plain_sources' => true, 'launchroom.git.insecure_hosts' => ['git-fixtures']]);
    GitFixtures::fake(SU_SHA);
    CarbonImmutable::setTestNow('2026-12-06 12:00:00');

    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    Alerts::channel($this->team, $this->owner);
    $this->server = Security::server($this->team, features: [DaemonFeature::Inventory, DaemonFeature::SecurityPatches]);
    $this->project = Projects::create($this->team, 'Shop');
    $this->api = suApp($this->project);
    $this->instance = $this->api->instances()->sole();
    $this->live = suDeployLive($this, $this->project);

    $this->inventory = Security::inventory($this->live, [Security::component('npm', 'nanoid', '3.3.6')]);
    Security::advisory(SU_ADVISORY, [
        'summary' => 'Predictable results in nanoid',
        'aliases' => ['CVE-2024-55565'], 'cve_ids' => ['CVE-2024-55565'],
        'affected' => [['ecosystem' => 'npm', 'name' => 'nanoid', 'fixed' => ['3.3.8']]],
    ]);
    Security::match('npm', 'nanoid', '3.3.6', [SU_ADVISORY]);
    $this->evaluate = fn (): array => resolve(EvaluateSecurityFindings::class)->handle($this->team);
    $this->sweep = fn (): array => resolve(StartSecurityUpdates::class)->handle(CarbonImmutable::now());
});

afterEach(fn () => CarbonImmutable::setTestNow());

function suApp(Project $project, string $name = 'api', ?Service $parent = null): Service
{
    return resolve(CreateService::class)->handle($project, CreateServiceData::from([
        'name' => $name,
        'kind' => ServiceKind::App,
        'source' => ['type' => 'git', 'provider' => 'git', 'repositoryId' => 0, 'fullName' => 'fixtures/node-hello', 'cloneUrl' => 'http://git-fixtures:8080/node-hello.git', 'branch' => 'main'],
    ]), null, AuditActor::system());
}

function suBuildTask(Deployment $deployment): DaemonTask
{
    return DaemonTask::query()->where('deployment_id', $deployment->id)->where('type', DaemonTaskType::Build->value)->latest('id')->firstOrFail();
}

/**
 * @param  list<array<string, mixed>>  $patches  BuildSummary.securityPatches
 */
function suFinishBuild(object $test, Deployment $deployment, array $patches = [], string $digest = 'd'): void
{
    $task = suBuildTask($deployment);
    resolve(LeaseTasks::class)->handle($test->server->refresh(), LeaseRequest::from(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 4, 'types' => ['build']]));
    $summary = ['builder' => 'railpack', 'builderReason' => 'preset', 'railpackVersion' => '0.42.0', 'provider' => 'node', 'port' => 3000];

    if ($patches !== []) {
        $summary['securityPatches'] = $patches;
    }

    resolve(CompleteTask::class)->handle($test->server, $task->refresh(), TaskCompletion::validateAndCreate([
        'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => $task->refresh()->attempt, 'outcome' => 'succeeded',
        'build' => ['image' => '127.0.0.1:5000/apps/'.strtolower($test->api->public_id).'@sha256:'.str_repeat($digest, 64), 'durationMs' => 1000, 'summary' => $summary],
    ]));
}

/** Deploys production and makes the app's deployment live. */
function suDeployLive(object $test, Project $project): Deployment
{
    resolve(DeployEnvironment::class)->handle($project->production()->sole(), null, AuditActor::system());
    $deployment = Deployment::query()->where('service_instance_id', $test->instance->id)->latest('id')->firstOrFail();
    suFinishBuild($test, $deployment);

    return suGoLive($test, $deployment);
}

/** The deployment is live (the rollout itself is tested elsewhere). */
function suGoLive(object $test, Deployment $deployment, ?CarbonImmutable $probationUntil = null): Deployment
{
    $deployment->refresh();
    $previous = $test->instance->refresh()->active_deployment_id;

    if ($previous !== null && $previous !== $deployment->id) {
        Deployment::query()->whereKey($previous)->update(['status' => DeploymentStatus::Superseded->value]);
    }

    $deployment->forceFill(['status' => DeploymentStatus::Active, 'went_live_at' => now(), 'finished_at' => now(), 'probation_until' => $probationUntil])->save();
    $test->instance->forceFill(['active_deployment_id' => $deployment->id])->save();

    return $deployment->refresh();
}

function suSecurityDeployment(): ?Deployment
{
    return Deployment::query()->where('trigger', DeploymentTrigger::SecurityUpdate->value)->latest('id')->first();
}

test('a fixable finding starts a patch at once and rebuilds the live version with it', function (): void {
    ($this->evaluate)();
    expect(SecurityFinding::query()->sole()->auto_fix)->toBe(AutoFixState::Expected);

    $result = ($this->sweep)();
    $deployment = suSecurityDeployment();
    $row = SecurityPatch::query()->sole();

    expect($result['deployments'])->toBe(1)
        ->and($deployment)->not->toBeNull()
        ->and($deployment->revision_id)->toBe($this->live->revision_id)
        ->and($deployment->commit_sha)->toBe($this->live->commit_sha)
        ->and($deployment->title)->toBe('Security update: nanoid')
        ->and($deployment->security_patches)->toEqual([['ecosystem' => 'npm', 'name' => 'nanoid', 'version' => '3.3.6', 'fixed' => '3.3.8']])
        // The patch list is part of the build key: the live image isn't reused.
        ->and($deployment->build_key)->not->toBe($this->live->build_key)
        ->and($row->status)->toBe(SecurityPatchStatus::Pending)
        ->and($row->deployment_id)->toBe($deployment->id)
        ->and($row->to_version)->toBe('3.3.8');

    $task = suBuildTask($deployment);
    expect($task->required_features)->toContain(DaemonFeature::SecurityPatches->value)
        ->and(json_decode(json_encode($task->spec->securityPatches), true))->toEqual([['ecosystem' => 'npm', 'name' => 'nanoid', 'version' => '3.3.6', 'fixed' => '3.3.8']]);

    // The security center says "Fixing automatically" while it runs.
    ($this->evaluate)();
    expect(SecurityFinding::query()->sole()->auto_fix)->toBe(AutoFixState::Pending);
});

test('the build’s result closes the row once probation is over', function (): void {
    ($this->evaluate)();
    ($this->sweep)();
    $deployment = suSecurityDeployment();
    suFinishBuild($this, $deployment, [
        ['ecosystem' => 'npm', 'name' => 'nanoid', 'version' => '3.3.6', 'fixed' => '3.3.8', 'status' => 'applied', 'to' => '3.3.11', 'source' => 'package-lock.json'],
    ], 'e');
    suGoLive($this, $deployment, probationUntil: CarbonImmutable::now()->addMinutes(10));

    expect(SecurityPatch::query()->sole()->status)->toBe(SecurityPatchStatus::Pending);

    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(11));
    ($this->sweep)();
    $row = SecurityPatch::query()->sole();

    expect($row->status)->toBe(SecurityPatchStatus::Deployed)
        ->and($row->to_version)->toBe('3.3.11')
        ->and($row->lockfile)->toBe('package-lock.json')
        ->and($row->finished_at)->not->toBeNull();

    // The inventory of the patched image reports the installed version, not the lockfile's.
    $spec = resolve(InventoryTasks::class)->spec($deployment->refresh(), (string) $deployment->image, 'linux/arm64');
    expect(json_decode(json_encode($spec['spec']->source?->patches), true))->toBe([['ecosystem' => 'npm', 'name' => 'nanoid', 'from' => '3.3.6', 'to' => '3.3.11']])
        ->and($spec['spec']->requiredFeatures())->toContain(DaemonFeature::SecurityPatches);

    // A later deploy keeps the patch while the lockfile still asks for 3.3.6.
    $next = resolve(RedeployService::class)->handle($this->instance->refresh(), null, null, AuditActor::system());
    expect($next->securityPatchList()[0]->name ?? null)->toBe('nanoid');
});

test('a skipped patch fails with its reason in plain words', function (): void {
    ($this->evaluate)();
    ($this->sweep)();
    $deployment = suSecurityDeployment();
    suFinishBuild($this, $deployment, [
        ['ecosystem' => 'npm', 'name' => 'nanoid', 'version' => '3.3.6', 'fixed' => '3.3.8', 'status' => 'skipped', 'reason' => 'resolution_failed', 'source' => 'package-lock.json'],
    ], 'e');
    suGoLive($this, $deployment);
    resolve(FinishSecurityPatches::class)->handle($deployment);

    $row = SecurityPatch::query()->sole();
    expect($row->status)->toBe(SecurityPatchStatus::Failed)
        ->and($row->failure)->toBe('Not updated: the package manager couldn’t move to the fixed version (version constraints or conflicts)');
});

test('at most one security rebuild an hour per app, never next to an unfinished deployment', function (): void {
    ($this->evaluate)();
    ($this->sweep)();
    $first = suSecurityDeployment();

    // While the first runs, a new finding waits with a pending row.
    Security::components($this->inventory, [Security::component('npm', 'cross-spawn', '7.0.3')]);
    Security::advisory('GHSA-3xgq-45jj-v275', ['affected' => [['ecosystem' => 'npm', 'name' => 'cross-spawn', 'fixed' => ['7.0.5']]], 'cwe_ids' => ['CWE-1333'], 'severity_label' => 'HIGH']);
    Security::match('npm', 'cross-spawn', '7.0.3', ['GHSA-3xgq-45jj-v275']);
    ($this->evaluate)();
    ($this->sweep)();

    $waiting = SecurityPatch::query()->where('name', 'cross-spawn')->sole();
    expect(Deployment::query()->where('trigger', DeploymentTrigger::SecurityUpdate->value)->count())->toBe(1)
        ->and($waiting->status)->toBe(SecurityPatchStatus::Pending)
        ->and($waiting->deployment_id)->toBeNull();

    // Done, but within the hour: still one. The patched image still has cross-spawn 7.0.3.
    suFinishBuild($this, $first, [], 'e');
    Security::inventory($first->refresh(), [Security::component('npm', 'cross-spawn', '7.0.3')]);
    suGoLive($this, $first);
    ($this->evaluate)();
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(30));
    ($this->sweep)();
    expect(Deployment::query()->where('trigger', DeploymentTrigger::SecurityUpdate->value)->count())->toBe(1);

    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(31));
    ($this->sweep)();
    $second = suSecurityDeployment();
    expect($second->id)->not->toBe($first->id)
        ->and(collect($second->securityPatchList())->pluck('name')->all())->toContain('cross-spawn')
        ->and($waiting->refresh()->deployment_id)->toBe($second->id);
});

test('a user deploy takes over a waiting patch and carries the list', function (): void {
    ($this->evaluate)();
    // An unfinished deployment of the user: the sweep only records the patch.
    $user = resolve(RedeployService::class)->handle($this->instance->refresh(), null, null, AuditActor::system());
    $row = SecurityPatch::query()->sole();

    expect($user->securityPatchList()[0]->fixed ?? null)->toBe('3.3.8')
        ->and($row->deployment_id)->toBe($user->id);

    ($this->sweep)();
    expect(suSecurityDeployment())->toBeNull()
        ->and(SecurityPatch::query()->count())->toBe(1);
});

test('switched off, nothing is patched and builds send no list', function (): void {
    $this->instance->forceFill(['security_updates' => false])->save();
    ($this->evaluate)();

    expect(SecurityFinding::query()->sole()->auto_fix)->toBe(AutoFixState::None)
        ->and(($this->sweep)()['deployments'])->toBe(0)
        ->and(SecurityPatch::query()->count())->toBe(0);

    $user = resolve(RedeployService::class)->handle($this->instance->refresh(), null, null, AuditActor::system());
    expect($user->security_patches)->toBeNull();
});

test('previews and other environments get no automatic update, previews no list', function (): void {
    ($this->evaluate)();
    $this->instance->environment->forceFill(['kind' => 'persistent'])->save();
    ($this->sweep)();

    expect(SecurityPatch::query()->count())->toBe(0)
        ->and(suSecurityDeployment())->toBeNull();

    $this->instance->environment->forceFill(['kind' => 'preview'])->save();
    expect(resolve(SecurityPatchList::class)->for($this->instance->refresh()))->toBe([]);
});

test('a rollback fails the patch and stops automatic retries until a newer fix or a user deploy', function (): void {
    ($this->evaluate)();
    ($this->sweep)();
    $deployment = suSecurityDeployment();
    suFinishBuild($this, $deployment, [
        ['ecosystem' => 'npm', 'name' => 'nanoid', 'version' => '3.3.6', 'fixed' => '3.3.8', 'status' => 'applied', 'to' => '3.3.8', 'source' => 'package-lock.json'],
    ], 'e');
    suGoLive($this, $deployment, probationUntil: CarbonImmutable::now()->addMinutes(10));

    // Probation rolls back (CheckProbation): a rollback deployment with a reason.
    $rollback = $this->live->replicate();
    $rollback->forceFill(['public_id' => null, 'trigger' => DeploymentTrigger::Rollback, 'rollback_reason' => 'It kept crashing.', 'status' => DeploymentStatus::Queued, 'created_at' => now()->addMinute()])->save();
    suGoLive($this, $rollback);
    resolve(FinishSecurityPatches::class)->handle($deployment->refresh());

    $row = SecurityPatch::query()->sole();
    expect($row->status)->toBe(SecurityPatchStatus::Failed)
        ->and($row->failure)->toContain('rolled it back');

    // The rollback of a security update raises no deploy_failed (the security center tells it once per package).
    resolve(RaiseDeployFailedAlerts::class)->handle(new DeploymentStatusChanged($rollback->id, DeploymentStatus::Routing, DeploymentStatus::Active));
    expect(Alert::query()->where('rule', AlertRule::DeployFailed->value)->exists())->toBeFalse();

    CarbonImmutable::setTestNow(CarbonImmutable::now()->addHours(2));
    ($this->evaluate)();
    ($this->sweep)();
    expect(SecurityPatch::query()->count())->toBe(1)
        ->and(Deployment::query()->where('trigger', DeploymentTrigger::SecurityUpdate->value)->count())->toBe(1);

    // The user's deploys don't carry the failed patch, so a broken update never blocks them.
    $user = resolve(RedeployService::class)->handle($this->instance->refresh(), null, null, AuditActor::system());
    expect($user->security_patches)->toBeNull();

    // Once a deploy of the user went live (it reuses the image: no patches, no build), launchroom tries again (once).
    expect(DaemonTask::query()->where('deployment_id', $user->id)->exists())->toBeFalse();
    suGoLive($this, $user)->forceFill(['inventory_id' => $this->live->refresh()->inventory_id])->save();
    ($this->evaluate)();
    ($this->sweep)();
    expect(SecurityPatch::query()->count())->toBe(2)
        ->and(Deployment::query()->where('trigger', DeploymentTrigger::SecurityUpdate->value)->count())->toBe(2);
});

test('no automatic update starts before the live image is scanned', function (): void {
    ($this->evaluate)();

    // A deploy of the user goes live and may contain the fix.
    $next = $this->live->refresh()->replicate(['inventory_id']);
    $next->forceFill(['public_id' => null, 'image' => '127.0.0.1:5000/apps/x@sha256:'.str_repeat('f', 64)])->save();
    suGoLive($this, $next);
    ($this->evaluate)();
    ($this->sweep)();

    expect(SecurityFinding::query()->sole()->status)->toBe(SecurityFindingStatus::Open)
        ->and(SecurityPatch::query()->count())->toBe(0)
        ->and(suSecurityDeployment())->toBeNull();

    // The scan finds the old version: now it starts.
    Security::inventory($next->refresh(), [Security::component('npm', 'nanoid', '3.3.6')]);
    ($this->evaluate)();
    ($this->sweep)();

    expect(SecurityPatch::query()->count())->toBe(1)
        ->and(suSecurityDeployment())->not->toBeNull();
});

test('a newer fixed version brings a failed patch back', function (): void {
    ($this->evaluate)();
    Security::patch($this->instance, 'nanoid', '3.3.6', '3.3.8', SecurityPatchStatus::Failed, failure: 'The build failed, so the update didn’t go live');
    ($this->evaluate)();
    ($this->sweep)();
    expect(SecurityPatch::query()->count())->toBe(1);

    Security::advisory(SU_ADVISORY, ['affected' => [['ecosystem' => 'npm', 'name' => 'nanoid', 'fixed' => ['3.3.9']]]]);
    ($this->evaluate)();
    ($this->sweep)();

    expect(SecurityPatch::query()->count())->toBe(2)
        ->and(SecurityPatch::query()->latest('id')->first()->to_version)->toBe('3.3.9');
});

test('a failed security deployment raises no deploy_failed and fails its patch', function (): void {
    ($this->evaluate)();
    ($this->sweep)();
    $deployment = suSecurityDeployment();
    $deployment->forceFill(['status' => DeploymentStatus::Failed, 'failure_class' => 'build_error', 'failure_message' => 'Build failed (install): npm ERR!'])->save();
    resolve(RaiseDeployFailedAlerts::class)->handle(new DeploymentStatusChanged($deployment->id, DeploymentStatus::Building, DeploymentStatus::Failed));
    resolve(FinishSecurityPatches::class)->handle($deployment);

    expect(Alert::query()->where('rule', AlertRule::DeployFailed->value)->exists())->toBeFalse()
        ->and(SecurityPatch::query()->sole()->failure)->toBe('The build failed, so the update didn’t go live');
});

test('without a build server that applies patches, builds run without them', function (): void {
    Server::query()->update(['daemon_features' => [DaemonFeature::Inventory->value]]);
    ($this->evaluate)();
    ($this->sweep)();
    $deployment = suSecurityDeployment();

    expect(suBuildTask($deployment)->spec->securityPatches ?? null)->toBeNull();
});

test('Settings → Build switches security updates for the app and its processes', function (): void {
    $worker = resolve(CreateService::class)->handle($this->project, CreateServiceData::from(['name' => 'queue', 'kind' => ServiceKind::Worker, 'parentServiceId' => $this->api->public_id]), null, AuditActor::system());
    $workerInstance = $worker->instances()->sole();
    $production = $this->instance->environment;
    $url = "/p/{$this->project->public_id}/{$production->public_id}/s/{$this->api->public_id}/security-updates";

    $this->actingAs($this->owner)->patchJson($url, ['enabled' => false])->assertOk()->assertJson(['enabled' => false]);

    expect($this->instance->refresh()->security_updates)->toBeFalse()
        ->and($workerInstance->refresh()->security_updates)->toBeFalse();
    $this->assertDatabaseHas('audit_events', ['action' => 'security.updates_changed']);

    $viewer = memberOf($this->team, TeamRole::Viewer);
    $this->actingAs($viewer)->patchJson($url, ['enabled' => true])->assertForbidden();
    $this->actingAs($this->owner)->patchJson("/p/{$this->project->public_id}/{$production->public_id}/s/{$worker->public_id}/security-updates", ['enabled' => true])->assertStatus(422);
});

test('an automatic rollback of a security update leaves auto-deploy on', function (): void {
    ($this->evaluate)();
    ($this->sweep)();
    $deployment = suSecurityDeployment();
    suFinishBuild($this, $deployment, [], 'e');
    suGoLive($this, $deployment);
    Deployment::query()->whereKey($this->live->id)->update(['status' => DeploymentStatus::Superseded->value]);

    resolve(RollbackDeployment::class)->handle($this->live->refresh(), null, AuditActor::system(), 'It kept crashing.');

    expect($this->instance->environment->refresh()->auto_deploy_paused)->toBeFalse();
});

test('at most two automatic security rebuilds of a team run at once', function (): void {
    foreach (['web', 'shop'] as $name) {
        $other = suApp($this->project, $name);
        Deployment::query()->create([
            'team_id' => $this->team->id, 'service_instance_id' => $other->instances()->sole()->id, 'environment_id' => $this->instance->environment_id,
            'trigger' => DeploymentTrigger::SecurityUpdate, 'queued_at' => now(),
        ]);
    }
    ($this->evaluate)();
    ($this->sweep)();

    // Waiting with a pending row, so the security center still says "Fixing automatically".
    expect(Deployment::query()->where('service_instance_id', $this->instance->id)->where('trigger', DeploymentTrigger::SecurityUpdate->value)->exists())->toBeFalse()
        ->and(SecurityPatch::query()->sole()->status)->toBe(SecurityPatchStatus::Pending);

    Deployment::query()->where('service_instance_id', '!=', $this->instance->id)->update(['status' => DeploymentStatus::Cancelled->value]);
    ($this->sweep)();
    expect(suSecurityDeployment()?->service_instance_id)->toBe($this->instance->id);
});

/** Another build of the user (the live deployment's spec again), waiting in the team's pool. */
function suUserBuild(object $test): DaemonTask
{
    return DaemonTask::query()->create([
        'team_id' => $test->team->id, 'type' => DaemonTaskType::Build, 'required_role' => ServerRole::Build, 'deployment_id' => $test->live->id,
        'spec' => suBuildTask($test->live)->spec, 'timeout_seconds' => 600, 'max_attempts' => 1,
    ]);
}

/** launchroomd leases builds up to its free build slots: one here. */
function suLease(object $test): void
{
    resolve(LeaseTasks::class)->handle($test->server->refresh(), LeaseRequest::from(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 1, 'types' => ['build']]));
}

test('user builds go first: security rebuilds start only into a free build slot and lease last', function (): void {
    // One build slot (4 cores). A build of the user waits in the pool.
    $user = suUserBuild($this);
    ($this->evaluate)();
    ($this->sweep)();
    expect(suSecurityDeployment())->toBeNull()
        ->and(SecurityPatch::query()->sole()->status)->toBe(SecurityPatchStatus::Pending);

    // It runs and holds the only slot: still waiting.
    suLease($this);
    expect($user->refresh()->status)->toBe(DaemonTaskStatus::Leased);
    ($this->sweep)();
    expect(suSecurityDeployment())->toBeNull();

    // The slot is free: the security rebuild starts.
    $user->forceFill(['status' => DaemonTaskStatus::Succeeded])->save();
    ($this->sweep)();
    $security = suBuildTask(suSecurityDeployment());

    // The user deploys again before the security build was leased: theirs
    // takes the free slot first, the security build waits in the pool.
    $next = suUserBuild($this);
    suLease($this);
    expect($next->refresh()->status)->toBe(DaemonTaskStatus::Leased)
        ->and($security->refresh()->status)->toBe(DaemonTaskStatus::Pending);

    $next->forceFill(['status' => DaemonTaskStatus::Succeeded])->save();
    suLease($this);
    expect($security->refresh()->status)->toBe(DaemonTaskStatus::Leased);
});

test('security rebuilds never take more build slots than are free, and a backlog drains', function (): void {
    // Another app's security rebuild builds on the only slot (cap 2 isn't reached).
    $web = suApp($this->project, 'web');
    $other = Deployment::query()->create([
        'team_id' => $this->team->id, 'service_instance_id' => $web->instances()->sole()->id, 'environment_id' => $this->instance->environment_id,
        'trigger' => DeploymentTrigger::SecurityUpdate, 'queued_at' => now(),
    ]);
    $task = DaemonTask::query()->create([
        'team_id' => $this->team->id, 'server_id' => $this->server->id, 'type' => DaemonTaskType::Build, 'deployment_id' => $other->id,
        'required_role' => ServerRole::Build, 'spec' => new stdClass, 'timeout_seconds' => 600, 'max_attempts' => 1,
    ]);
    $task->forceFill(['status' => DaemonTaskStatus::Leased])->save();
    ($this->evaluate)();
    ($this->sweep)();
    expect(Deployment::query()->where('service_instance_id', $this->instance->id)->where('trigger', DeploymentTrigger::SecurityUpdate->value)->exists())->toBeFalse();

    // Its build is done (it still rolls out): the slot is free, the next app starts.
    $task->forceFill(['status' => DaemonTaskStatus::Succeeded])->save();
    ($this->sweep)();
    expect(suSecurityDeployment()?->service_instance_id)->toBe($this->instance->id);

});

test('PHP is fixed by the rebuild itself: the build key changes, launchroomd gets no patch for it, the row closes once live', function (): void {
    Security::match('npm', 'nanoid', '3.3.6', []);
    Security::components($this->inventory, [Security::component('binary', 'php', '8.4.21', ['scope' => 'unknown'])]);
    Security::advisory('BIT-php-2026-1', ['affected' => [['ecosystem' => 'Bitnami', 'name' => 'php', 'fixed' => ['8.4.26']]], 'severity_label' => 'HIGH']);
    Security::match('Bitnami', 'php', '8.4.21', ['BIT-php-2026-1']);
    ($this->evaluate)();

    expect(SecurityFinding::query()->sole()->auto_fix)->toBe(AutoFixState::Expected);

    ($this->sweep)();
    $deployment = suSecurityDeployment();

    expect($deployment)->not->toBeNull()
        ->and($deployment->security_patches)->toEqual([['ecosystem' => 'binary', 'name' => 'php', 'version' => '8.4.21', 'fixed' => '8.4.26']])
        ->and($deployment->build_key)->not->toBe($this->live->build_key)
        ->and(suBuildTask($deployment)->spec->securityPatches ?? null)->toBeNull();

    suFinishBuild($this, $deployment, [], 'f');
    suGoLive($this, $deployment);
    ($this->sweep)();

    $rows = resolve(DeploymentDetailView::class)->get($deployment->refresh())->securityPatches;
    expect(SecurityPatch::query()->sole()->status)->toBe(SecurityPatchStatus::Deployed)
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]->name)->toBe('PHP')
        ->and($rows[0]->rebuild)->toBeTrue();
});
