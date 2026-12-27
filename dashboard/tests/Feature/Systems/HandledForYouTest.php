<?php

declare(strict_types=1);

use App\Actions\Alerts\RaiseAlert;
use App\Data\Alerts\AlertSignal;
use App\Data\Attention\AttentionItemData;
use App\Data\Systems\HandledLineData;
use App\Data\Systems\HandledRowData;
use App\Data\Systems\SystemStatusData;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertSeverity;
use App\Enums\DaemonFeature;
use App\Enums\DeploymentStatus;
use App\Enums\ServerStatus;
use App\Enums\StatusTone;
use App\Enums\Systems\SystemState;
use App\Enums\TeamRole;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Queries\HandledForYou;
use App\Queries\ProjectSummaries;
use App\Queries\SystemStatus;
use App\Queries\TeamAttention;
use App\Support\Links;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
| D167, docs/08 §26: one status for the systems badge, from the sources Needs
| you and Activity read, so it never says ok while either shows a problem;
| and the System status view behind it.
*/

beforeEach(fn () => Projects::useTestKek());

function systemStatus(DeploymentUi $world, ?User $user = null): SystemStatusData
{
    return resolve(SystemStatus::class)->for($world->team, $user ?? $world->member(TeamRole::Viewer));
}

test('a healthy team is ok', function (): void {
    $world = DeploymentUi::make();

    expect(systemStatus($world))
        ->state->toBe(SystemState::Ok)
        ->count->toBe(0)
        ->items->toBe([]);
});

test('a team without an approved server has nothing to be ok about', function (): void {
    $team = Team::factory()->create();
    $user = memberOf($team, TeamRole::Owner);

    expect(resolve(SystemStatus::class)->for($team, $user))
        ->state->toBe(SystemState::Empty)
        ->count->toBe(0);
});

test('a failed service and an offline server need attention, as in Needs attention', function (): void {
    $world = DeploymentUi::make();
    $deployment = $world->latest($world->web);
    Deployment::query()->whereKey($deployment->id)->update(['status' => DeploymentStatus::Failed->value]);
    ServiceInstance::query()->whereKey($deployment->service_instance_id)->update(['active_deployment_id' => null]);
    Server::query()->whereKey($world->server->id)->update(['status' => ServerStatus::Offline->value, 'last_seen_at' => now()->subDays(40)]);

    $status = systemStatus($world);

    $needsYou = resolve(TeamAttention::class)->all($world->team, $world->member(TeamRole::Viewer), resolve(ProjectSummaries::class)->for($world->team));

    // The same rows Needs attention shows: the server, and each service it took down.
    expect($status->state)->toBe(SystemState::NeedsYou)
        ->and($status->count)->toBe(count($needsYou))
        ->and(array_map(fn (AttentionItemData $item): string => $item->key, $status->items))->toEqualCanonicalizing(array_map(fn (AttentionItemData $item): string => $item->key, $needsYou))
        ->and(array_unique(array_map(fn (AttentionItemData $item): string => $item->kind, $status->items)))->toEqualCanonicalizing(['service', 'server']);
});

test('staged changes are work in progress, not something that needs attention', function (): void {
    $world = DeploymentUi::make();
    $world->variable('DEBUG', 'true');

    expect(systemStatus($world)->state)->toBe(SystemState::Ok);
});

test('a firing alert no row covers needs attention; available updates never do', function (): void {
    $world = DeploymentUi::make();
    $raise = resolve(RaiseAlert::class);
    $raise->handle(new AlertSignal(team: $world->team, rule: AlertRule::CpuHigh, subject: 'server:'.$world->server->public_id,
        title: 'CPU is high on server-1', summary: 'High.', severity: AlertSeverity::Warning));
    $raise->handle(new AlertSignal(team: $world->team, rule: AlertRule::UpdateAvailable, subject: 'update:0.2.0',
        title: 'launchroom 0.2.0 is available', summary: 'New.'));

    $status = systemStatus($world, $world->member(TeamRole::Admin));

    expect($status->count)->toBe(1)
        ->and($status->items[0]->kind)->toBe('alert')
        ->and($status->items[0]->title)->toBe('CPU is high on server-1')
        ->and($status->items[0]->href)->toStartWith('/');
});

test('an alert a row already covers is counted once', function (): void {
    $world = DeploymentUi::make();
    resolve(RaiseAlert::class)->handle(new AlertSignal(team: $world->team, rule: AlertRule::BackupFailed, subject: 'control_plane:backup',
        title: 'launchroom’s own backup failed', summary: 'Failed.', severity: AlertSeverity::Critical, href: route('backups.index', absolute: false)));

    $status = systemStatus($world, $world->member(TeamRole::Admin));

    expect($status->count)->toBe(1)
        ->and($status->items[0]->kind)->toBe('backup');
});

test('another team\'s problems never reach the badge', function (): void {
    $world = DeploymentUi::make();
    $other = DeploymentUi::make();
    Server::query()->whereKey($other->server->id)->update(['status' => ServerStatus::Offline->value]);

    expect(systemStatus($world)->state)->toBe(SystemState::Ok);
});

test('the view shows the servers and what runs by itself, with an empty CPU slot', function (): void {
    $world = DeploymentUi::make();
    $view = resolve(HandledForYou::class)->for($world->team, $world->member(TeamRole::Viewer));

    expect($view->status->state)->toBe(SystemState::Ok)
        ->and($view->servers)->toHaveCount(1)
        ->and($view->servers[0]->id)->toBe($world->server->public_id)
        ->and($view->servers[0]->workloads)->toBeGreaterThan(0)
        ->and($view->servers[0]->cpu)->toBeNull()
        ->and(array_map(fn (HandledRowData $row): string => $row->key, $view->rows))->toContain('backups', 'certificates', 'security_updates', 'recoveries')
        ->and($view->recoveries)->toBe([])
        ->and($view->recoveryCount)->toBe(0)
        ->and(json_encode($view))->not->toContain($world->server->public_ipv4);
});

test('the CPU line comes from the last hour of steal', function (): void {
    $world = DeploymentUi::make();
    $world->server->forceFill(['daemon_features' => [DaemonFeature::HostSteal->value]])->save();
    $minutes = fn (float $steal) => DB::table('server_metric_samples')->insert(array_map(static fn (int $i): array => [
        'server_id' => $world->server->id, 'resolution' => 1, 'cpu_pct' => 30.0, 'steal_pct' => $steal,
        'at' => CarbonImmutable::now()->startOfMinute()->subMinutes($i)->toIso8601String(),
    ], range(1, 50)));
    $cpu = fn () => resolve(HandledForYou::class)->for($world->team, $world->member(TeamRole::Viewer))->servers[0]->cpu;

    $minutes(0.5);
    expect($cpu())->toEqual(new HandledLineData(StatusTone::Active, 'Gets its full CPU.'));

    DB::table('server_metric_samples')->where('server_id', $world->server->id)->delete();
    $minutes(18.0);
    expect($cpu())->toEqual(new HandledLineData(StatusTone::Warning, 'Other customers on its host take 18% of its CPU.', Links::server($world->server)));
});

test('the badge needs a signed-in user', function (): void {
    $this->getJson(route('handled.status'))->assertUnauthorized();
    $this->getJson(route('handled.data'))->assertUnauthorized();
});

test('the badge and the view are team members only, and /handled opens the view over Projects', function (): void {
    $world = DeploymentUi::make();
    $viewer = $world->member(TeamRole::Viewer);

    $this->actingAs($viewer)->getJson(route('handled.status'))
        ->assertOk()
        ->assertJsonPath('state', 'ok')
        ->assertJsonPath('count', 0);

    $this->actingAs($viewer)->getJson(route('handled.data'))
        ->assertOk()
        ->assertJsonPath('status.state', 'ok')
        ->assertJsonPath('servers.0.id', $world->server->public_id)
        ->assertJsonPath('servers.0.cpu', null);

    $this->actingAs($viewer)->get(route('handled.show'))
        ->assertRedirect(route('projects.index', ['handled' => 1]));
});
