<?php

declare(strict_types=1);

use App\Broadcasting\UserBoundPusherBroadcaster;
use App\Enums\TeamRole;
use App\Events\Account\AccountSessionsEnded;
use App\Events\Teams\MemberAccessChanged;
use App\Listeners\Teams\DisconnectRealtimeOnAccessChange;
use App\Models\Team;
use App\Models\User;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Pusher\Pusher;

/*
 * A removed or demoted member loses the realtime subscriptions their old
 * access allowed (docs/09 R7): every private-channel authorization carries
 * the user id, and an access change ends that user's Reverb connections.
 */

function useSigningReverb(): void
{
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
        'broadcasting.connections.reverb.options.host' => 'localhost',
    ]);
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');
}

test('private-channel authorizations are bound to the user, and the signature covers it (AUTHZ-5)', function (): void {
    useSigningReverb();
    $team = Team::factory()->create();
    $member = memberOf($team, TeamRole::Viewer);
    $channel = "private-servers.{$team->public_id}";

    $response = $this->actingAs($member)
        ->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel])
        ->assertOk();

    $data = json_encode(['user_id' => (string) $member->id]);

    expect(Broadcast::driver())->toBeInstanceOf(UserBoundPusherBroadcaster::class)
        ->and($response->json('channel_data'))->toBe($data)
        ->and($response->json('auth'))->toBe('test-key:'.hash_hmac('sha256', "1234.5678:{$channel}:{$data}", 'test-secret'));
});

test('an access change ends the member’s realtime connections (AUTHZ-5)', function (): void {
    $pusher = Mockery::mock(Pusher::class);
    $pusher->shouldReceive('terminateUserConnections')->once()->with('42')->andReturn((object) []);
    Broadcast::extend('fake-pusher', fn (): PusherBroadcaster => new PusherBroadcaster($pusher));
    config(['broadcasting.connections.fake' => ['driver' => 'fake-pusher'], 'broadcasting.default' => 'fake']);
    Broadcast::forgetDrivers();

    resolve(DisconnectRealtimeOnAccessChange::class)->handle(new MemberAccessChanged(1, 42));

    expect(Event::hasListeners(MemberAccessChanged::class))->toBeTrue();
});

test('an unreachable Reverb never fails the access change', function (): void {
    $pusher = Mockery::mock(Pusher::class);
    $pusher->shouldReceive('terminateUserConnections')->andThrow(new RuntimeException('connection refused'));
    Broadcast::extend('fake-pusher', fn (): PusherBroadcaster => new PusherBroadcaster($pusher));
    config(['broadcasting.connections.fake' => ['driver' => 'fake-pusher'], 'broadcasting.default' => 'fake']);
    Broadcast::forgetDrivers();

    resolve(DisconnectRealtimeOnAccessChange::class)->handle(new MemberAccessChanged(1, 42));
})->throwsNoExceptions();

test('a credential change that signs out other sessions also ends their realtime connections', function (): void {
    $pusher = Mockery::mock(Pusher::class);
    $pusher->shouldReceive('terminateUserConnections')->once()->with('42')->andReturn((object) []);
    Broadcast::extend('fake-pusher', fn (): PusherBroadcaster => new PusherBroadcaster($pusher));
    config(['broadcasting.connections.fake' => ['driver' => 'fake-pusher'], 'broadcasting.default' => 'fake']);
    Broadcast::forgetDrivers();

    resolve(DisconnectRealtimeOnAccessChange::class)->handleSessionsEnded(new AccountSessionsEnded(42));

    expect(Event::hasListeners(AccountSessionsEnded::class))->toBeTrue();

    Event::fake([AccountSessionsEnded::class]);
    $user = User::factory()->create();
    $user->endOtherSessions();

    Event::assertDispatched(AccountSessionsEnded::class, fn (AccountSessionsEnded $event): bool => $event->userId === $user->id);
});
