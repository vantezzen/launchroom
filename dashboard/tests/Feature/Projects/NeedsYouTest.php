<?php

declare(strict_types=1);

use App\Actions\Alerts\RaiseAlert;
use App\Actions\Connections\CreateConnection;
use App\Data\Alerts\AlertSignal;
use App\Data\Audit\AuditActor;
use App\Data\Canvas\NodeStatusData;
use App\Enums\Alerts\AlertChannelKind;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertSeverity;
use App\Enums\ConnectionMode;
use App\Enums\ConnectionStyle;
use App\Enums\DeploymentStatus;
use App\Enums\NodeStatusReason;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\StatusTone;
use App\Enums\TeamRole;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Queries\ProjectSummaries;
use App\Queries\StagedChangesView;
use App\Queries\TeamAttention;
use App\Support\Canvas\ServiceProblems;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Alerts;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

beforeEach(fn () => Projects::useTestKek());

/** web's latest deployment failed and nothing of it is live. */
function failWeb(DeploymentUi $world): Deployment
{
    $deployment = $world->latest($world->web);
    Deployment::query()->whereKey($deployment->id)->update(['status' => DeploymentStatus::Failed->value]);
    ServiceInstance::query()->whereKey($deployment->service_instance_id)->update(['active_deployment_id' => null]);

    return $deployment;
}

test('a healthy team needs nothing, in the first response', function (): void {
    $world = DeploymentUi::make();
    $viewer = $world->member(TeamRole::Viewer);

    expect(resolve(TeamAttention::class)->for($world->team, $viewer, resolve(ProjectSummaries::class)->for($world->team)))->toBe([]);

    $this->actingAs($viewer)
        ->get(route('projects.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('projects/index')
            ->where('attention.items', [])
            ->where('attention.more', 0)
            ->etc());
});

test('a failed service is named on its card and links to why', function (): void {
    $world = DeploymentUi::make();
    $healthy = Projects::create($world->team, 'aaa');
    Projects::image($healthy, 'site');
    // Cards sort by recent activity: "aaa" was last touched before shop's deploys.
    Project::query()->whereKey($healthy->id)->update(['updated_at' => now()->subDays(30)]);
    $failed = failWeb($world);
    $href = route('deployments.show', $world->deploymentArgs($failed), absolute: false);

    $this->actingAs($world->member(TeamRole::Viewer))
        ->get(route('projects.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('projects.0.id', $world->project->public_id)
            ->where('projects.1.id', $healthy->public_id)
            ->where('projects.0.environments.0.status.state', 'failed')
            ->has('projects.0.environments.0.problems', 1)
            ->where('projects.0.environments.0.problems.0.serviceId', $world->web->public_id)
            ->where('projects.0.environments.0.problems.0.sentence', 'web failed to deploy')
            ->where('projects.0.environments.0.problems.0.href', $href)
            ->where('projects.1.environments.0.problems', [])
            ->where('attention.items.0.kind', 'service')
            ->where('attention.items.0.state', 'failed')
            ->where('attention.items.0.title', 'web failed to deploy')
            ->where('attention.items.0.context', 'shop')
            ->where('attention.items.0.href', $href)
            ->where('attention.items.0.action', 'See why')
            ->etc());
});

test('problems read as sentences and crashes link to the service, which says why', function (): void {
    expect(ServiceProblems::sentence('api', new NodeStatusData(StatusTone::Warning, NodeStatusReason::LastDeployFailed, 'Last deploy failed')))->toBe('The last deploy of api failed')
        ->and(ServiceProblems::sentence('api', new NodeStatusData(StatusTone::Failed, NodeStatusReason::Crashed, 'Crashed')))->toBe('api crashed')
        ->and(ServiceProblems::sentence('db', new NodeStatusData(StatusTone::Warning, NodeStatusReason::Paused, 'Paused: postgres is being imported', detail: 'postgres is being imported')))->toBe('db is paused: postgres is being imported');

    $crashed = ServiceProblems::for('prj_A', 'env_B', 'svc_C', 'api', new NodeStatusData(StatusTone::Failed, NodeStatusReason::Crashed, 'Crashed', null, 'dpl_D'));
    $live = ServiceProblems::for('prj_A', 'env_B', 'svc_C', 'api', new NodeStatusData(StatusTone::Active, NodeStatusReason::Live, 'Live'));

    expect($crashed?->href)->toEndWith('/s/svc_C/deployments')
        ->and($crashed?->link)->toBe('See why')
        ->and($live)->toBeNull();
});

test('servers that are down, staged changes and paused auto-deploy need attention; other teams never show', function (): void {
    $world = DeploymentUi::make();
    $other = DeploymentUi::make();
    Server::query()->whereKey($world->server->id)->update(['status' => ServerStatus::Unreachable->value]);
    Server::query()->whereKey($other->server->id)->update(['status' => ServerStatus::Unreachable->value]);
    $world->variable('LOG_LEVEL', 'debug');
    $world->production->forceFill(['auto_deploy_paused' => true])->save();
    $viewer = $world->member(TeamRole::Viewer);

    $items = collect(resolve(TeamAttention::class)->for($world->team, $viewer, resolve(ProjectSummaries::class)->for($world->team)));

    expect($items->pluck('kind')->all())->toBe(['server', 'staged', 'paused'])
        ->and($items[0]->title)->toBe("{$world->server->name} is offline")
        ->and($items[0]->href)->toBe(route('servers.show', [$world->server->public_id], absolute: false))
        ->and($items[1]->title)->toBe('1 change is waiting to deploy')
        ->and($items[1]->href)->toBe(route('staged-changes.show', $world->envArgs(), absolute: false))
        ->and($items[2]->context)->toBe('shop')
        ->and(json_encode($items->all()))->not->toContain($other->server->public_id)
        // Never variable values.
        ->and(json_encode($items->all()))->not->toContain('debug');
});

test('an enabled channel whose last message failed needs attention from people who manage it (D175)', function (): void {
    $world = DeploymentUi::make();
    $admin = $world->member(TeamRole::Admin);
    $broken = Alerts::channel($world->team, $admin);
    $broken->recordDelivery(false, 'Slack answered 404.');
    $this->travel(TeamAttention::MAX_AGE_DAYS + 1)->days();
    $paused = Alerts::channel($world->team, $admin, AlertChannelKind::Discord);
    $paused->recordDelivery(false, 'Gone.');
    $paused->forceFill(['enabled' => false])->save();
    $rows = static fn (User $user) => collect(resolve(TeamAttention::class)->for($world->team, $user, []))->where('kind', 'channel')->values();

    expect($rows($admin))->toHaveCount(1)
        ->and($rows($admin)[0]->title)->toBe("Notifications to {$broken->name} don’t arrive")
        ->and($rows($admin)[0]->detail)->toBe('Slack answered 404.')
        ->and($rows($world->member(TeamRole::Developer)))->toBeEmpty();

    $broken->recordDelivery(true);
    expect($rows($admin))->toBeEmpty();
});

test('failed and overdue backups need attention, launchroom\'s own included, and link to where they are fixed', function (): void {
    $world = DeploymentUi::make();
    $other = DeploymentUi::make();
    $raise = resolve(RaiseAlert::class);
    $href = '/p/'.$world->project->public_id.'/'.$world->production->public_id.'/s/'.$world->postgres->public_id.'/settings/backups';
    $raise->handle(new AlertSignal(team: $world->team, rule: AlertRule::BackupFailed, subject: 'backup_overdue:'.$world->postgres->public_id,
        title: 'postgres hasn’t been backed up for 30 hours', summary: 'Overdue.', severity: AlertSeverity::Warning,
        href: $href, project: $world->project, environment: $world->production));
    $raise->handle(new AlertSignal(team: $world->team, rule: AlertRule::BackupFailed, subject: 'control_plane:backup',
        title: 'launchroom’s own backup failed', summary: 'Failed.', severity: AlertSeverity::Critical, href: route('backups.index', absolute: false)));
    $raise->handle(new AlertSignal(team: $other->team, rule: AlertRule::BackupFailed, subject: 'control_plane:backup',
        title: 'Another team’s backup failed', summary: 'Failed.'));
    // Other rules have their own rows (or none).
    $raise->handle(new AlertSignal(team: $world->team, rule: AlertRule::CpuHigh, subject: 'server:'.$world->server->public_id,
        title: 'CPU is high', summary: 'High.'));

    $items = collect(resolve(TeamAttention::class)->for($world->team, $world->member(TeamRole::Viewer), resolve(ProjectSummaries::class)->for($world->team)))
        ->where('kind', 'backup')->values();

    expect($items)->toHaveCount(2)
        ->and($items[0]->title)->toBe('launchroom’s own backup failed')
        ->and($items[0]->state)->toBe(StatusTone::Failed)
        ->and($items[0]->context)->toBeNull()
        ->and($items[0]->href)->toBe('/settings/backups')
        ->and($items[1]->state)->toBe(StatusTone::Warning)
        ->and($items[1]->context)->toBe('shop')
        ->and($items[1]->href)->toBe($href)
        ->and($items[1]->action)->toBe('See why');
});

test('an offline server that runs nothing and serves no traffic is a warning', function (): void {
    $world = DeploymentUi::make();
    [$empty] = Projects::server($world->team, [ServerRole::Runtime], ip: '203.0.113.9');
    Server::query()->whereKey([$empty->id, $world->server->id])->update(['status' => ServerStatus::Unreachable->value]);

    $items = collect(resolve(TeamAttention::class)->for($world->team, $world->member(TeamRole::Viewer), []))->where('kind', 'server')->values();

    expect($items->pluck('title')->all())->toBe(["{$world->server->name} is offline", "{$empty->name} is offline"])
        ->and($items[0]->state)->toBe(StatusTone::Failed)
        ->and($items[1]->state)->toBe(StatusTone::Warning)
        ->and($items[1]->detail)->toBe('Nothing runs there.');
});

test('counting staged changes takes the same number of queries for one project as for several, and counts what the review shows', function (): void {
    $team = Team::factory()->create();
    $view = resolve(StagedChangesView::class);
    $count = static function () use ($team, $view): array {
        $environments = Environment::query()->where('team_id', $team->id)->orderBy('id')->get();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $counts = $view->counts($environments);
        DB::disableQueryLog();

        return [$counts, count(DB::getQueryLog()), $environments];
    };
    $fill = static function (Project $project): void {
        $web = Projects::image($project, 'web');
        $postgres = Projects::postgres($project);
        resolve(CreateConnection::class)->handle($web, $postgres, ConnectionMode::Private, ConnectionStyle::Url, null, AuditActor::system());
    };

    $fill(Projects::create($team, 'one'));
    [, $before] = $count();
    $fill(Projects::create($team, 'two'));
    Projects::image(Projects::create($team, 'three'), 'api');
    [$counts, $after, $environments] = $count();

    expect($after)->toBe($before)->and($counts)->toHaveCount(3);

    foreach ($environments as $environment) {
        expect($counts[$environment->id])->toBe($view->get($environment)->count)->toBeGreaterThan(0);
    }
});
