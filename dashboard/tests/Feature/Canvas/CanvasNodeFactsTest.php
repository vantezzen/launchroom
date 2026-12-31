<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Security\EvaluateSecurityFindings;
use App\Data\Audit\AuditActor;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\VerificationReason;
use App\Enums\DaemonTaskType;
use App\Enums\LogSourceKind;
use App\Enums\TeamRole;
use App\Models\Backups\BackupVerification;
use App\Models\DaemonTask;
use App\Models\Security\SecurityFinding;
use App\Models\Team;
use App\Queries\Canvas\FirstDeployProgress;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Support\Backups;
use Tests\Support\DeploymentUi;
use Tests\Support\LogChunks;
use Tests\Support\Projects;
use Tests\Support\Security;

/*
| What a canvas node says beyond its status (U22, U30, U48, D120): broken
| references before Apply, "N security updates", the last test restore of
| a database, and a first deploy's steps with its newest log line.
*/

beforeEach(function (): void {
    Projects::useTestKek();
});

/**
 * The canvas node of the service called `$name`.
 *
 * @return array<string, mixed>
 */
function nodeNamed(DeploymentUi $world, string $name): array
{
    $nodes = test()->actingAs($world->member(TeamRole::Viewer))
        ->get(route('projects.canvas', $world->envArgs()))
        ->assertOk()
        ->viewData('page')['props']['nodes'];

    return collect($nodes)->firstWhere('name', $name);
}

test('a staged broken reference marks its service, nothing else', function (): void {
    $world = DeploymentUi::make();

    expect(nodeNamed($world, 'web')['brokenReferences'])->toBe(0);

    $world->variable('BROKEN', '${{nowhere.KEY}}');
    $world->variable('ALSO', '${{postgres.NOPE}}');

    expect(nodeNamed($world, 'web')['brokenReferences'])->toBe(2)
        ->and(nodeNamed($world, 'postgres')['brokenReferences'])->toBe(0);
});

test('a first deploy shows its steps and newest log line until it is live', function (): void {
    $world = DeploymentUi::make(deploy: false);
    resolve(DeployEnvironment::class)->handle($world->production, null, AuditActor::system());
    $deployment = $world->latest($world->web);
    $task = DaemonTask::query()->create([
        'team_id' => $world->team->id,
        'server_id' => $world->server->id,
        'deployment_id' => $deployment->id,
        'type' => DaemonTaskType::Plan,
        'spec' => (object) [],
        'max_attempts' => 1,
        'timeout_seconds' => 60,
    ]);
    LogChunks::create([
        'team_id' => $world->team->id,
        'server_id' => $world->server->id,
        'daemon_task_id' => $task->id,
        'source_kind' => LogSourceKind::Task,
        'source_id' => $task->public_id,
        'seq' => 1,
        'lines' => [
            ['time' => '2026-10-18T12:00:00.000Z', 'stream' => 'stdout', 'text' => 'Pulling nginx'],
            ['time' => '2026-10-18T12:00:01.000Z', 'stream' => 'stdout', 'text' => "\e[32m#5 [2/4] RUN npm ci\e[0m"],
            ['time' => '2026-10-18T12:00:02.000Z', 'stream' => 'stdout', 'text' => '   '],
        ],
        'created_at' => now(),
    ]);

    $node = nodeNamed($world, 'web');

    expect($node['firstDeploy']['deploymentId'])->toBe($deployment->public_id)
        ->and(array_column($node['firstDeploy']['steps'], 'label'))->toBe(['Start', 'Health check', 'Route'])
        ->and($node['firstDeploy']['lastLine'])->toBe('[2/4] RUN npm ci');

    for ($i = 0; $i < 4; $i++) {
        Projects::report($world->server);
    }

    expect(nodeNamed($world, 'web')['firstDeploy'])->toBeNull();
});

test('later deploys of a live service show no first-deploy progress', function (): void {
    $world = DeploymentUi::make();
    $world->variable('GREETING', 'hello');
    resolve(DeployEnvironment::class)->handle($world->production, null, AuditActor::system());

    expect(nodeNamed($world, 'web')['status']['state'])->toBe('progress')
        ->and(nodeNamed($world, 'web')['firstDeploy'])->toBeNull();
});

test('a log line loses colour codes and control characters and is capped', function (): void {
    expect(FirstDeployProgress::lastText([['text' => "\e[1;31mERROR\e[0m\tdone\r"]]))->toBe('ERROR done')
        ->and(FirstDeployProgress::lastText([['text' => ''], ['text' => "\e[0m"]]))->toBeNull()
        ->and(mb_strlen((string) FirstDeployProgress::lastText([['text' => str_repeat('x', 500)]])))->toBe(200);
});

test('a database node says when a test restore last passed', function (): void {
    Backups::fakeEnvironment();
    [$team, , , $database] = Backups::runningPostgres();
    $owner = memberOf($team, TeamRole::Owner);
    $destination = Backups::destination($team, $owner, makeDefault: true);
    $url = route('projects.canvas', [$database->environment->project, $database->environment]);
    $node = fn () => collect($this->actingAs($owner)->get($url)->viewData('page')['props']['nodes'])->firstWhere('kind', 'database');

    expect($node()['restoreTestedAt'])->toBeNull();

    $verification = fn (string $status, string $finished) => BackupVerification::query()->create([
        'team_id' => $team->id,
        'service_instance_id' => $database->id,
        'destination_id' => $destination->id,
        'subject' => BackupSubject::Database,
        'snapshot_id' => str_repeat('a', 64),
        'reason' => VerificationReason::Scheduled,
    ])->forceFill(['status' => $status, 'finished_at' => CarbonImmutable::parse($finished)])->save();

    $verification('passed', '2026-10-11 03:00:00');
    $verification('failed', '2026-10-18 03:00:00');

    expect($node()['restoreTestedAt'])->toStartWith('2026-10-11T03:00:00');
});

test('a service with open action-needed findings says how many security updates it has', function (): void {
    Security::fakeDns();
    Http::fake(['*' => Http::response(['results' => []])]);
    $team = Team::factory()->create();
    Security::server($team);
    $project = Projects::create($team, 'Shop');
    [, $instance, $deployment] = Security::liveService($project, 'api', image: '127.0.0.1:5000/apps/x@'.Security::DIGEST);
    Security::inventory($deployment, [Security::component('npm', 'lodash', '4.17.20')]);
    Security::advisory('GHSA-35jh-r3h4-6jhm', ['aliases' => ['CVE-2021-23337'], 'cve_ids' => ['CVE-2021-23337']]);
    Security::match('npm', 'lodash', '4.17.20', ['GHSA-35jh-r3h4-6jhm']);
    resolve(EvaluateSecurityFindings::class)->handle($team);
    $finding = SecurityFinding::query()->sole();

    $this->actingAs(memberOf($team, TeamRole::Viewer))
        ->get(route('projects.canvas', [$project, $instance->environment]))
        ->assertInertia(fn ($page) => $page
            ->where('nodes.0.securityUpdates', 1)
            ->where('nodes.0.securityFinding', $finding->public_id));
});

test('the last line of a build is what a step wrote, without BuildKit bookkeeping', function (): void {
    $lines = static fn (string ...$texts): array => array_map(static fn (string $text): array => ['text' => $text], $texts);

    expect(FirstDeployProgress::lastText($lines("#9 \e[32m✓\e[39m 3 modules transformed.", '#9 ', '#9 DONE 1.9s', '#5 CACHED', '#25 time="2026-12-28T17:52:59Z" level=info msg="starting"')))->toBe('✓ 3 modules transformed.')
        ->and(FirstDeployProgress::lastText($lines('#17 npm install', '#8 DONE 0.6s')))->toBe('npm install')
        ->and(FirstDeployProgress::lastText($lines('#14 go build -o out', '#14 mise WARN  deprecated [idiomatic.go.mod]', '#1 No build cache yet for this service in the registry. Steps this server built before are reused.')))->toBe('go build -o out')
        ->and(FirstDeployProgress::lastText($lines('DONE 3 files copied')))->toBe('DONE 3 files copied')
        ->and(FirstDeployProgress::lastText($lines('#8 DONE 0.6s')))->toBeNull();
});
