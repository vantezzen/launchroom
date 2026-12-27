<?php

declare(strict_types=1);

use App\Enums\WorkloadPhase;
use App\Models\Placement;
use App\Models\Server;
use App\Queries\RunningContainers;
use App\Support\TerminalText;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\Backups;

/*
| `./launchroom ps` and `./launchroom console NAME` (D169, docs/11 §2.3):
| names for containers, and the one container a name means.
*/

beforeEach(function (): void {
    [, $this->server, , $this->db] = Backups::runningPostgres();
    $this->server->forceFill(['is_control_plane' => true, 'name' => 'main'])->save();
    $this->placement = Placement::query()->where('service_instance_id', $this->db->id)->sole();
    $this->container = RunningContainers::containerName($this->placement->workload_id);
    $this->db->service->forceFill(['name' => 'Umami DB', 'slug' => 'umami-db'])->save();
    $this->db->environment->project->forceFill(['name' => 'Analytics'])->save();
    $this->env = $this->db->environment->name;
});

/**
 * @return array{int, string}
 */
function lrFind(string $name): array
{
    return [Artisan::call('launchroom:containers', ['name' => $name]), trim(Artisan::output())];
}

test('a service, its path and its container name all mean the same container', function (): void {
    foreach (['Umami DB', 'umami-db', 'UMAMI-DB', 'analytics/umami-db', "Analytics / {$this->env} / Umami DB", $this->container] as $name) {
        expect(lrFind($name))->toBe([0, "{$this->container}\tpostgres"]);
    }

    expect($this->container)->toMatch('/^lr-wl_[a-z0-9]+$/');
});

test('an unknown or hostile name finds nothing and is printed without control characters', function (): void {
    foreach (['nope', 'other/umami-db', '', ' ', '/', '//', '--help', '%', '_', "umami-db\n", "\e[31mred\e[0m", '<fg=red>x</>', '$(id)'] as $name) {
        [$code, $out] = lrFind($name);

        if (trim($name) === 'umami-db') {
            expect($code)->toBe(0);

            continue;
        }

        expect($code)->toBe(1)->and($out)->toContain('./launchroom ps')->not->toMatch('/[\x00-\x09\x0b-\x1f]/');
    }

    expect(lrFind('<fg=red>x</>')[1])->toContain('“<fg=red>x</>”');
});

test('several matches are listed with their full names and none is chosen', function (): void {
    $second = $this->placement->replicate(['workload_id', 'slot']);
    $second->forceFill(['workload_id' => 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9M8', 'slot' => 1])->save();

    [$code, $out] = lrFind('umami-db');
    expect($code)->toBe(1)
        ->and($out)->toContain('matches 2 containers')->toContain($this->container)->toContain('lr-wl_01j9z8x7w6v5t4s3r2q1p0n9m8')
        ->toContain("Analytics / {$this->env} / Umami DB")
        ->and(lrFind('lr-wl_01j9z8x7w6v5t4s3r2q1p0n9m8')[0])->toBe(0);
});

test('a service on another server names that server', function (): void {
    $other = Server::factory()->online()->create(['team_id' => $this->server->team_id, 'name' => 'fra-2']);
    $this->placement->forceFill(['server_id' => $other->id])->save();

    [$code, $out] = lrFind('umami-db');
    expect($code)->toBe(1)->and($out)->toContain('runs on fra-2, not on this server');
});

test('a stopped service isn’t offered', function (): void {
    $this->placement->forceFill(['phase' => WorkloadPhase::Exited])->save();
    expect(lrFind('umami-db')[0])->toBe(1);
});

test('names are cleaned for the terminal and columns line up', function (): void {
    expect(TerminalText::clean("a\e[2J\u{202E}b\nc\u{2028}"))->toBe('a[2Jbc')
        ->and(TerminalText::clean("bad \xFF bytes"))->toBe('bad ? bytes')
        ->and(TerminalText::clean(str_repeat('x', 100), 10))->toBe('xxxxxxxxx…')
        ->and(TerminalText::table(['A', 'B'], [['日本', '1'], ['x', '2']]))->toBe(['A     B', '日本  1', 'x     2']);
});
