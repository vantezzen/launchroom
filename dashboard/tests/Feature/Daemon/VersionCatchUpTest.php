<?php

declare(strict_types=1);

use App\Actions\Servers\CatchUpDesiredVersion;
use App\Actions\Servers\RenderNodeState;
use App\Enums\ServerRole;
use App\Jobs\RenderServerNodeState;
use App\Models\NodeStateVersion;
use App\Models\Server;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeDaemon;
use Tests\Support\Projects;

/*
| After a control-plane restore from an older backup, servers run NodeState
| versions this database never rendered (PROTOCOL-3, RELIABILITY-1). The
| dashboard must publish its state after theirs, and never count their
| version as applied.
*/

beforeEach(function (): void {
    $this->seed = random_bytes(32);
    $this->server = Server::factory()->withSigningSeed($this->seed)->online()->create(['roles' => [ServerRole::Runtime]]);
    $this->first = resolve(RenderNodeState::class)->handle($this->server)->version;
    $this->server->refresh();
});

test('a report of a version beyond the desired one raises it and publishes the state after it', function (): void {
    $restored = $this->server->desired_version;
    $observedBefore = $this->server->observed_version;

    Projects::report($this->server, appliedVersion: $restored + 30);

    $server = $this->server->refresh();
    expect($server->desired_version)->toBeGreaterThan($restored + 30)
        ->and($server->observed_version)->toBe($observedBefore)
        ->and($server->observed_version)->toBeLessThan($server->desired_version);

    $latest = NodeStateVersion::query()->where('server_id', $server->id)->orderByDesc('version')->firstOrFail();
    expect($latest->version)->toBe($restored + 31)
        // Same content as before the catch-up, under the new number.
        ->and($latest->document_hash)->toBe($this->first->document_hash);

    // Once the server applies it, it counts as applied.
    Projects::report($server, appliedVersion: $restored + 31);
    expect($server->refresh()->observed_version)->toBe($restored + 31);
});

test('a state request with a newer have gets the current state as the next version, not 304', function (): void {
    $daemon = new FakeDaemon($this->seed)->as($this->server->public_id);
    $have = $this->server->desired_version + 12;

    $response = $daemon->send($this, 'GET', "/daemon/v1/state?have={$have}")->assertOk();

    expect($response->json('version'))->toBe($have + 1)
        ->and($this->server->refresh()->desired_version)->toBe($have + 1);
    $daemon->send($this, 'GET', '/daemon/v1/state?have='.($have + 1))->assertStatus(304);
});

test('an implausible jump is refused and changes nothing', function (): void {
    $desired = $this->server->desired_version;

    expect(resolve(CatchUpDesiredVersion::class)->handle($this->server, $desired + CatchUpDesiredVersion::MAX_CATCH_UP + 1))->toBeNull()
        ->and(resolve(CatchUpDesiredVersion::class)->handle($this->server, $desired))->toBeNull()
        ->and($this->server->refresh()->desired_version)->toBe($desired);
});

test('a normal report still counts the applied version as observed', function (): void {
    Projects::report($this->server, appliedVersion: $this->server->desired_version);

    $server = $this->server->refresh();
    expect($server->observed_version)->toBe($server->desired_version)
        ->and($server->desired_version)->toBe($this->first->version);
});

test('while the catch-up render is queued, the old version still does not count as applied', function (): void {
    Queue::fake([RenderServerNodeState::class]);
    $restored = $this->server->desired_version;
    $observedBefore = $this->server->observed_version;

    Projects::report($this->server, appliedVersion: $restored + 30);
    Queue::assertPushed(RenderServerNodeState::class);
    expect($this->server->refresh()->desired_version)->toBe($restored + 30);

    // The next report arrives before the render ran: desired equals the
    // server's old number, but that version was never rendered here.
    Projects::report($this->server, appliedVersion: $restored + 30);
    expect($this->server->refresh()->observed_version)->toBe($observedBefore);

    // A state poll in that window renders the next version itself.
    $daemon = new FakeDaemon($this->seed)->as($this->server->public_id);
    $response = $daemon->send($this, 'GET', '/daemon/v1/state?have='.($restored + 30))->assertOk();
    expect($response->json('version'))->toBe($restored + 31);

    Projects::report($this->server, appliedVersion: $restored + 31);
    expect($this->server->refresh()->observed_version)->toBe($restored + 31);
});
