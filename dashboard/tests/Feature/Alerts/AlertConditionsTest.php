<?php

declare(strict_types=1);

use App\Actions\Alerts\EvaluateAlertConditions;
use App\Actions\Connections\CreateConnection;
use App\Actions\Deployments\DeployEnvironment;
use App\Data\Audit\AuditActor;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertSeverity;
use App\Enums\Alerts\AlertStatus;
use App\Enums\ConnectionMode;
use App\Enums\ConnectionStyle;
use App\Enums\DeploymentStatus;
use App\Enums\RemoteAccess\RemoteAccessKind;
use App\Enums\ServerStatus;
use App\Enums\TaskBackedAccessStatus;
use App\Enums\TeamRole;
use App\Enums\WorkloadPhase;
use App\Events\DeploymentStatusChanged;
use App\Events\ServerStatusChanged;
use App\Models\Alerts\Alert;
use App\Models\Alerts\AlertRuleSetting;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\Placement;
use App\Models\RemoteAccess\RemoteAccess;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Alerts;
use Tests\Support\Projects;

beforeEach(function (): void {
    Projects::useTestKek();
    Alerts::fakeDns();
    Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
    CarbonImmutable::setTestNow('2026-10-20 12:00:30');
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    Alerts::channel($this->team, $this->owner);
    [$this->server] = Projects::server($this->team);
    $this->server->forceFill(['name' => 'fra-1'])->save();
    $this->project = Projects::create($this->team, 'Shop');
    Projects::image($this->project, 'web');
    resolve(DeployEnvironment::class)->handle($this->project->production()->sole(), null, AuditActor::system());
    $this->instance = ServiceInstance::query()->whereHas('environment', fn (Builder $q) => $q->where('project_id', $this->project->id))->sole();
    $this->placement = Placement::query()->where('service_instance_id', $this->instance->id)->sole();
    $this->instance->forceFill(['active_deployment_id' => $this->placement->deployment_id])->save();
    $this->evaluate = fn (): array => resolve(EvaluateAlertConditions::class)->handle();
});

afterEach(fn () => CarbonImmutable::setTestNow());

function firing(AlertRule $rule): ?Alert
{
    return Alert::query()->where('rule', $rule->value)->where('status', AlertStatus::Firing->value)->first();
}

/**
 * @param  array<string, mixed>  $values
 */
function hostMinutes(int $serverId, int $minutes, array $values): void
{
    for ($i = 1; $i <= $minutes; $i++) {
        DB::table('server_metric_samples')->upsert([[
            'server_id' => $serverId, 'resolution' => 1, 'at' => CarbonImmutable::now()->startOfMinute()->subMinutes($i)->toIso8601String(),
            'cpu_pct' => 10.0, 'mem_used_mb' => 1000, 'mem_total_mb' => 8000, 'disk_used_mb' => 10_000, 'disk_total_mb' => 100_000, ...$values,
        ]], ['server_id', 'resolution', 'at'], ['cpu_pct', 'mem_used_mb', 'mem_total_mb', 'disk_used_mb', 'disk_total_mb', ...(array_key_exists('steal_pct', $values) ? ['steal_pct'] : [])]);
    }
}

test('CPU and memory alert after the configured duration and resolve with hysteresis', function (): void {
    hostMinutes($this->server->id, 10, ['cpu_pct' => 95.0, 'mem_used_mb' => 7600]);
    ($this->evaluate)();

    $cpu = firing(AlertRule::CpuHigh);
    expect($cpu?->subject_key)->toBe('server:'.$this->server->public_id)
        ->and($cpu?->title)->toBe('High CPU usage on fra-1')
        ->and($cpu?->severity)->toBe(AlertSeverity::Warning)
        ->and(firing(AlertRule::MemoryHigh)?->title)->toBe('fra-1 is low on memory');

    // 85 %: below the threshold but above the resolve bar (80): still firing.
    hostMinutes($this->server->id, 10, ['cpu_pct' => 85.0, 'mem_used_mb' => 1000]);
    ($this->evaluate)();
    expect(firing(AlertRule::CpuHigh)?->id)->toBe($cpu?->id)
        ->and(firing(AlertRule::MemoryHigh))->toBeNull();

    hostMinutes($this->server->id, 10, ['cpu_pct' => 40.0]);
    ($this->evaluate)();
    expect(firing(AlertRule::CpuHigh))->toBeNull()
        ->and($cpu?->refresh()->resolve_reason)->toBe('CPU is back to normal.');
});

test('CPU that other customers of the host take doesn\'t count as the server being busy (D168)', function (): void {
    hostMinutes($this->server->id, 10, ['cpu_pct' => 95.0, 'steal_pct' => 40.0]);
    ($this->evaluate)();
    expect(firing(AlertRule::CpuHigh))->toBeNull();

    hostMinutes($this->server->id, 10, ['cpu_pct' => 99.0, 'steal_pct' => 5.0]);
    ($this->evaluate)();
    expect(firing(AlertRule::CpuHigh)?->summary)->toContain('CPU averaged 94%');
});

test('thresholds follow the team settings, and too few minutes never alert', function (): void {
    AlertRuleSetting::query()->create(['team_id' => $this->team->id, 'rule' => AlertRule::CpuHigh, 'enabled' => true, 'threshold' => 50, 'duration_minutes' => 5]);
    hostMinutes($this->server->id, 2, ['cpu_pct' => 60.0]);
    ($this->evaluate)();
    expect(firing(AlertRule::CpuHigh))->toBeNull();

    hostMinutes($this->server->id, 5, ['cpu_pct' => 60.0]);
    ($this->evaluate)();
    expect(firing(AlertRule::CpuHigh))->not->toBeNull();
});

test('a nearly full disk alerts, turns critical past 95 % and resolves 5 points below', function (): void {
    hostMinutes($this->server->id, 1, ['disk_used_mb' => 92_000]);
    ($this->evaluate)();
    expect(firing(AlertRule::DiskFull)?->severity)->toBe(AlertSeverity::Warning)
        ->and(firing(AlertRule::DiskFull)?->facts)->toBe(['Disk' => '92% full']);

    hostMinutes($this->server->id, 1, ['disk_used_mb' => 96_000]);
    ($this->evaluate)();
    expect(firing(AlertRule::DiskFull)?->severity)->toBe(AlertSeverity::Critical);

    hostMinutes($this->server->id, 1, ['disk_used_mb' => 84_000]);
    ($this->evaluate)();
    expect(firing(AlertRule::DiskFull))->toBeNull();
});

test('a service answering with errors alerts once there is enough traffic', function (): void {
    $sample = fn (int $requests, int $errors, int $minutesAgo) => DB::table('request_metric_samples')->upsert([[
        'server_id' => $this->server->id, 'route_id' => 'rt_01JB7Z6X9Q3T8M5N2P4R6S8V0W', 'resolution' => 1,
        'at' => CarbonImmutable::now()->startOfMinute()->subMinutes($minutesAgo)->toIso8601String(),
        'service_instance_id' => $this->instance->id, 'project_id' => $this->project->id, 'requests' => $requests, 'status_5xx' => $errors,
    ]], ['server_id', 'route_id', 'resolution', 'at'], ['requests', 'status_5xx']);

    $sample(20, 10, 1);
    ($this->evaluate)();
    expect(firing(AlertRule::ErrorRateHigh))->toBeNull(); // 20 requests: not enough to judge

    foreach (range(1, 4) as $m) {
        $sample(100, 30, $m);
    }
    ($this->evaluate)();
    $alert = firing(AlertRule::ErrorRateHigh);
    expect($alert?->subject_key)->toBe('service:'.$this->instance->public_id)
        ->and($alert?->severity)->toBe(AlertSeverity::Critical)
        ->and($alert?->summary)->toBe('30% of requests failed with a server error in the last 5 minutes.')
        ->and($alert?->project_id)->toBe($this->project->id);

    foreach (range(1, 5) as $m) {
        $sample(100, 1, $m);
    }
    ($this->evaluate)();
    expect(firing(AlertRule::ErrorRateHigh))->toBeNull();
});

test('a certificate close to expiry alerts and resolves once renewed', function (): void {
    $domain = Domain::query()->create(['team_id' => $this->team->id, 'service_instance_id' => $this->instance->id, 'hostname' => 'shop.example.com', 'kind' => 'custom']);
    $domain->forceFill(['cert_expires_at' => now()->addDays(2), 'cert_error' => 'DNS problem: NXDOMAIN'])->save();

    ($this->evaluate)();
    $alert = firing(AlertRule::CertificateExpiring);
    expect($alert?->title)->toBe('The certificate for shop.example.com is about to expire')
        ->and($alert?->severity)->toBe(AlertSeverity::Critical)
        ->and($alert?->facts['Last error'] ?? null)->toBe('DNS problem: NXDOMAIN');

    $domain->forceFill(['cert_expires_at' => now()->addDays(89)])->save();
    ($this->evaluate)();
    expect(firing(AlertRule::CertificateExpiring))->toBeNull();
});

test('local *.localhost certificates (12-hour internal ones) never alert', function (): void {
    $domain = Domain::query()->create(['team_id' => $this->team->id, 'service_instance_id' => $this->instance->id, 'hostname' => 'web-production.shop.localhost', 'kind' => 'generated']);
    $domain->forceFill(['cert_expires_at' => now()->addHours(6)])->save();

    ($this->evaluate)();

    expect(firing(AlertRule::CertificateExpiring))->toBeNull();
});

test('an unhealthy service alerts after 3 minutes and resolves after 3 healthy ones', function (): void {
    $this->placement->forceFill(['phase' => WorkloadPhase::Unhealthy, 'message' => 'probe failed: connection refused'])->save();

    ($this->evaluate)();
    expect(firing(AlertRule::ServiceUnhealthy))->toBeNull();

    CarbonImmutable::setTestNow('2026-10-20 12:04:00');
    ($this->evaluate)();
    $alert = firing(AlertRule::ServiceUnhealthy);
    expect($alert?->title)->toBe('web is unhealthy in production')
        ->and($alert?->summary)->toBe('No replica is passing its health check. Its logs usually say why.')
        ->and($alert?->facts)->toMatchArray(['Replicas' => '0 of 1 healthy', 'Last message' => 'probe failed: connection refused']);

    $this->placement->forceFill(['phase' => WorkloadPhase::Healthy])->save();
    CarbonImmutable::setTestNow('2026-10-20 12:05:00');
    ($this->evaluate)();
    expect(firing(AlertRule::ServiceUnhealthy))->not->toBeNull();

    CarbonImmutable::setTestNow('2026-10-20 12:08:30');
    ($this->evaluate)();
    expect(firing(AlertRule::ServiceUnhealthy))->toBeNull();
});

test('a replica that keeps restarting counts as crash-looping', function (): void {
    $this->placement->forceFill(['phase' => WorkloadPhase::Running, 'restart_count' => 1])->save();
    ($this->evaluate)();

    foreach ([['12:02:00', 3], ['12:03:00', 4], ['12:06:00', 6]] as [$time, $count]) {
        CarbonImmutable::setTestNow("2026-10-20 {$time}");
        $this->placement->forceFill(['restart_count' => $count])->save();
        ($this->evaluate)();
    }

    expect(firing(AlertRule::ServiceUnhealthy)?->title)->toBe('web keeps restarting in production')
        ->and(firing(AlertRule::ServiceUnhealthy)?->facts['Restarts'] ?? null)->toBe('5 in 10 min');
});

test('replicas on servers that are not online are the server\'s alert, not the service\'s', function (): void {
    $this->placement->forceFill(['phase' => WorkloadPhase::Exited])->save();
    $this->server->forceFill(['status' => ServerStatus::Offline])->save();

    ($this->evaluate)();
    CarbonImmutable::setTestNow('2026-10-20 12:05:00');
    ($this->evaluate)();

    expect(firing(AlertRule::ServiceUnhealthy))->toBeNull();
});

test('a failed deploy alerts with the reassurance; the next live deploy resolves it; previews never alert', function (): void {
    $deployment = Deployment::query()->whereKey($this->placement->deployment_id)->sole();
    $deployment->forceFill(['commit_sha' => '3b7d5e1aaaaaaa'])->save();
    $failed = $deployment->replicate(['public_id']);
    $failed->forceFill(['public_id' => PublicId::generate('dpl'), 'commit_sha' => '9f00c2dbbbbbbb', 'status' => DeploymentStatus::Failed, 'failure_message' => "Build failed: pnpm lockfile is out of date\nmore"])->save();

    event(new DeploymentStatusChanged($failed->id, DeploymentStatus::Building, DeploymentStatus::Failed));

    $alert = firing(AlertRule::DeployFailed);
    expect($alert?->title)->toBe('web failed to deploy to production')
        ->and($alert?->summary)->toBe('Build failed: pnpm lockfile is out of date. Production still serves 3b7d5e1.')
        ->and($alert?->severity)->toBe(AlertSeverity::Critical)
        ->and($alert?->facts['Commit'] ?? null)->toBe('9f00c2d')
        ->and($alert?->occurrence)->toBe($failed->public_id)
        ->and($alert?->href)->toBe("/p/{$this->project->public_id}/{$this->project->production()->sole()->public_id}/d/{$failed->public_id}");

    event(new DeploymentStatusChanged($deployment->id, DeploymentStatus::Routing, DeploymentStatus::Active));
    expect(firing(AlertRule::DeployFailed))->toBeNull()
        ->and($alert?->refresh()->resolve_reason)->toBe('3b7d5e1 is live in production.');

    $failed->environment->forceFill(['kind' => 'preview'])->save();
    event(new DeploymentStatusChanged($failed->id, DeploymentStatus::Building, DeploymentStatus::Failed));
    expect(firing(AlertRule::DeployFailed))->toBeNull();
});

test('a server going offline alerts; coming back resolves it', function (): void {
    event(new ServerStatusChanged($this->server->id, ServerStatus::Unreachable, ServerStatus::Offline));

    expect(firing(AlertRule::ServerOffline)?->title)->toBe('fra-1 is offline')
        ->and(firing(AlertRule::ServerOffline)?->server_id)->toBe($this->server->id);

    event(new ServerStatusChanged($this->server->id, ServerStatus::Offline, ServerStatus::Online));
    expect(firing(AlertRule::ServerOffline))->toBeNull();
});

test('the evaluator is idempotent and the command runs', function (): void {
    hostMinutes($this->server->id, 10, ['cpu_pct' => 99.0]);

    expect(($this->evaluate)())->toBe(['raised' => 1, 'resolved' => 0])
        ->and(($this->evaluate)())->toBe(['raised' => 0, 'resolved' => 0]);

    $this->artisan('launchroom:alerts:evaluate')->assertSuccessful();
    $this->artisan('launchroom:alerts:prune')->assertSuccessful();
    expect(Alert::query()->count())->toBe(1);
});

test('more services don\'t mean more queries', function (): void {
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->evaluate)();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    ($this->evaluate)(); // what the first run of a minute loads
    $one = $queries();

    foreach (['api', 'worker', 'mail'] as $name) {
        Projects::image($this->project, $name);
    }

    resolve(DeployEnvironment::class)->handle($this->project->production()->sole(), null, AuditActor::system());

    foreach (Placement::query()->where('service_instance_id', '!=', $this->instance->id)->get() as $placement) {
        ServiceInstance::query()->whereKey($placement->service_instance_id)->update(['active_deployment_id' => $placement->deployment_id]);
    }

    expect(ServiceInstance::query()->whereNotNull('active_deployment_id')->count())->toBe(4)
        ->and($queries())->toBe($one);
});

test('alert links land on the filtered view of what is wrong', function (): void {
    $environment = $this->project->production()->sole();
    $service = "/p/{$this->project->public_id}/{$environment->public_id}/s/{$this->instance->service->public_id}";
    $now = CarbonImmutable::now();

    hostMinutes($this->server->id, 10, ['cpu_pct' => 95.0, 'disk_used_mb' => 92_000]);
    $domain = Domain::query()->create(['team_id' => $this->team->id, 'service_instance_id' => $this->instance->id, 'hostname' => 'shop.example.com', 'kind' => 'custom']);
    $domain->forceFill(['cert_expires_at' => now()->addDays(2)])->save();
    $this->server->forceFill(['waf_status' => ['state' => 'error', 'since' => $now->subMinutes(10)->toIso8601String(), 'routes' => 1, 'reportedAt' => $now->toIso8601String(), 'message' => 'refused']])->save();
    ($this->evaluate)();

    expect(firing(AlertRule::CpuHigh)?->href)->toBe("/servers/{$this->server->public_id}/resources?range=1h")
        ->and(firing(AlertRule::DiskFull)?->href)->toBe("/storage/servers/{$this->server->public_id}")
        ->and(firing(AlertRule::CertificateExpiring)?->href)->toBe("{$service}/settings/domains#shop.example.com")
        ->and(firing(AlertRule::WafUnavailable)?->href)->toBe('/security#firewall');

    $this->placement->forceFill(['phase' => WorkloadPhase::Unhealthy])->save();
    ($this->evaluate)();
    CarbonImmutable::setTestNow('2026-10-20 12:04:00');
    ($this->evaluate)();
    $now = CarbonImmutable::now();
    expect(firing(AlertRule::ServiceUnhealthy)?->href)
        ->toBe("{$service}/logs?q=level%3Aerror&from={$now->subMinutes(10)->getTimestamp()}&to={$now->getTimestamp()}");
});

test('an error-rate alert right after a deploy names the deploy and links to it', function (): void {
    $deployment = Deployment::query()->whereKey($this->placement->deployment_id)->sole();
    $deployment->forceFill(['status' => DeploymentStatus::Active, 'commit_sha' => '3b7d5e1aaaaaaa', 'finished_at' => CarbonImmutable::now()->subMinutes(4), 'went_live_at' => CarbonImmutable::now()->subMinutes(4)])->save();

    foreach (range(1, 4) as $m) {
        DB::table('request_metric_samples')->upsert([[
            'server_id' => $this->server->id, 'route_id' => 'rt_01JB7Z6X9Q3T8M5N2P4R6S8V0W', 'resolution' => 1,
            'at' => CarbonImmutable::now()->startOfMinute()->subMinutes($m)->toIso8601String(),
            'service_instance_id' => $this->instance->id, 'project_id' => $this->project->id, 'requests' => 100, 'status_5xx' => 30,
        ]], ['server_id', 'route_id', 'resolution', 'at'], ['requests', 'status_5xx']);
    }

    ($this->evaluate)();
    $alert = firing(AlertRule::ErrorRateHigh);
    $environment = $this->project->production()->sole();

    expect($alert?->facts['Started'] ?? null)->toBe('4 minutes after deploy 3b7d5e1')
        ->and($alert?->href)->toBe("/p/{$this->project->public_id}/{$environment->public_id}/d/{$deployment->public_id}");

    // A minute later the fact still measures from when the alert opened.
    CarbonImmutable::setTestNow('2026-10-20 12:01:30');
    ($this->evaluate)();
    expect(firing(AlertRule::ErrorRateHigh)?->facts['Started'] ?? null)->toBe('4 minutes after deploy 3b7d5e1');
});

test('a hibernating service never alerts as down (D115)', function (): void {
    $this->placement->forceFill(['phase' => WorkloadPhase::Hibernating])->save();

    ($this->evaluate)();
    CarbonImmutable::setTestNow('2026-10-20 12:30:00');
    ($this->evaluate)();

    expect(firing(AlertRule::ServiceUnhealthy))->toBeNull();
});

test('a database that runs out of connections names who connects and how often (D180)', function (): void {
    $database = Projects::postgres($this->project, 'db');
    $web = Service::query()->where('project_id', $this->project->id)->where('slug', 'web')->sole();
    resolve(CreateConnection::class)->handle($web, $database, ConnectionMode::Private, ConnectionStyle::Url, null, AuditActor::system());
    Projects::report($this->server);
    Projects::report($this->server);
    resolve(DeployEnvironment::class)->handle($this->project->production()->sole(), null, AuditActor::system());
    Projects::report($this->server);
    Projects::report($this->server);
    $db = ServiceInstance::query()->where('service_id', $database->id)->sole();
    $place = (static fn (ServiceInstance $instance): Placement => Placement::query()->where('deployment_id', $instance->refresh()->active_deployment_id)->sole());
    $dbPlacement = $place($db);
    $second = $place($this->instance)->replicate(['public_id']);
    $second->forceFill(['workload_id' => PublicId::generate('wl'), 'slot' => 1])->save();
    $minutes = function (int $used) use ($dbPlacement, $db): void {
        foreach (range(1, 3) as $m) {
            DB::table('workload_metric_samples')->upsert([[
                'workload_id' => $dbPlacement->workload_id, 'resolution' => 1, 'at' => CarbonImmutable::now()->startOfMinute()->subMinutes($m)->toIso8601String(),
                'server_id' => $this->server->id, 'service_instance_id' => $db->id, 'project_id' => $this->project->id, 'replica' => 0, 'connections' => $used, 'max_connections' => 100,
            ]], ['workload_id', 'resolution', 'at'], ['connections']);
        }
        ($this->evaluate)();
    };

    $minutes(79);
    expect(firing(AlertRule::ConnectionsHigh))->toBeNull();
    $minutes(84);
    $alert = firing(AlertRule::ConnectionsHigh);
    expect($alert?->title)->toBe('db is running out of connections in production')
        ->and($alert?->summary)->toContain('84 of the 100 connections')->toContain('web (2 replicas) connects to it.')->toContain('Every replica opens its own pool')
        ->and($alert?->severity)->toBe(AlertSeverity::Warning);
    // People's own connections are named too (D182).
    $access = new RemoteAccess(['team_id' => $db->team_id, 'project_id' => $this->project->id, 'environment_id' => $db->environment_id, 'service_instance_id' => $db->id, 'user_id' => User::factory()->create()->id,
        'kind' => RemoteAccessKind::Database, 'workload_id' => $dbPlacement->workload_id, 'username' => 'lr_tmp_abcdef012345', 'allow_from' => ['203.0.113.7/32'], 'idle_seconds' => 900, 'max_seconds' => 7200, 'expires_at' => now()->addHour()]);
    $access->forceFill(['status' => TaskBackedAccessStatus::Open, 'active_connections' => 25])->save();
    $minutes(85);
    expect(firing(AlertRule::ConnectionsHigh)?->summary)->toContain('25 of them come from a temporary access, opened in the dashboard or by launchroom run. web (2 replicas) connects to it.');
    // A little less keeps it firing, clearly less resolves it.
    $minutes(75);
    expect(firing(AlertRule::ConnectionsHigh))->not->toBeNull();
    $minutes(40);
    expect(firing(AlertRule::ConnectionsHigh))->toBeNull();
});
