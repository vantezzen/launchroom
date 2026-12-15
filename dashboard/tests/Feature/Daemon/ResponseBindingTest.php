<?php

declare(strict_types=1);

use App\Actions\Servers\CreateEnrollment;
use App\Data\Audit\AuditActor;
use App\Data\Servers\CreateEnrollmentData;
use App\Enums\DaemonTaskType;
use App\Enums\ServerRole;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Services\Crypto\Signer;
use Tests\Support\FakeDaemon;
use Tests\Support\ResponseSignature;

/*
| Response signatures bound to their request (protocol/SIGNING.md §3.1,
| PROTOCOL-1/2): launchroomd asks with X-Lr-Response-Binding, and the
| signature then covers the request it answers plus the body. Older daemons
| get the body alone, never for bytes the dashboard didn't render.
*/

beforeEach(function (): void {
    $seed = random_bytes(32);
    $this->server = Server::factory()->withSigningSeed($seed)->online()->create(['roles' => [ServerRole::Runtime]]);
    $this->daemon = new FakeDaemon($seed)->as($this->server->public_id);
    $signer = resolve(Signer::class);
    $this->keys = [$signer->kid => $signer->publicKey()];
});

test('a bound request gets a signature over its request and body, never over the body alone', function (): void {
    $response = $this->daemon->bound()->send($this, 'GET', '/daemon/v1/state?have=0')->assertOk();
    $body = (string) $response->getContent();
    $header = (string) $response->headers->get('X-LR-Signature');
    $binding = $this->daemon->lastBinding;

    expect($binding)->not->toBeNull()
        ->and($binding['path'])->toBe('/daemon/v1/state')
        ->and($binding['query'])->toBe('?have=0')
        ->and($binding['keyId'])->toBe($this->server->public_id)
        ->and(ResponseSignature::verifyBound($header, $body, $binding, $this->keys))->toBeTrue()
        ->and(ResponseSignature::verify($header, $body, $this->keys))->toBeFalse()
        ->and($response->headers->get('X-Lr-Response-Binding'))->toBe('v1');

    // The same answer to another request (a replay) does not verify.
    $replayed = [...$binding, 'nonce' => 'AAAAAAAAAAAAAAAAAAAAAA'];
    $otherEndpoint = [...$binding, 'path' => '/daemon/v1/tasks/lease', 'method' => 'POST', 'query' => '?'];
    $otherServer = [...$binding, 'keyId' => 'srv_01J9Z8X7W6V5T4S3R2Q1P0N9ZZ'];

    expect(ResponseSignature::verifyBound($header, $body, $replayed, $this->keys))->toBeFalse()
        ->and(ResponseSignature::verifyBound($header, $body, $otherEndpoint, $this->keys))->toBeFalse()
        ->and(ResponseSignature::verifyBound($header, $body, $otherServer, $this->keys))->toBeFalse();
});

test('a daemon before response binding still gets JSON documents signed over the body', function (): void {
    $response = $this->daemon->send($this, 'GET', '/daemon/v1/state?have=0')->assertOk();

    expect(ResponseSignature::verify((string) $response->headers->get('X-LR-Signature'), (string) $response->getContent(), $this->keys))->toBeTrue()
        ->and($response->headers->has('X-Lr-Response-Binding'))->toBeFalse();
});

test('leases and heartbeat results name the server only for daemons that bind responses', function (): void {
    $create = fn (): DaemonTask => DaemonTask::query()->create([
        'team_id' => $this->server->team_id, 'type' => DaemonTaskType::Logs, 'max_attempts' => 1,
        'spec' => (object) ['workload' => 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7', 'tail' => 100, 'follow' => false],
    ]);
    $leaseBody = ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 4, 'types' => ['logs']];

    $create();
    $legacy = $this->daemon->send($this, 'POST', '/daemon/v1/tasks/lease', $leaseBody)->assertOk();
    expect($legacy->json())->not->toHaveKey('serverId')
        ->and($legacy->json('tasks'))->toHaveCount(1);

    $task = $create();
    $bound = $this->daemon->bound()->send($this, 'POST', '/daemon/v1/tasks/lease', $leaseBody)->assertOk();
    expect($bound->json('serverId'))->toBe($this->server->public_id)
        ->and(ResponseSignature::verifyBound((string) $bound->headers->get('X-LR-Signature'), (string) $bound->getContent(), $this->daemon->lastBinding, $this->keys))->toBeTrue();

    $heartbeat = ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskHeartbeat', 'attempt' => 1];
    $hb = $this->daemon->send($this, 'POST', "/daemon/v1/tasks/{$task->public_id}/heartbeat", $heartbeat)->assertOk();
    expect($hb->json('serverId'))->toBe($this->server->public_id);

    $legacyHb = $this->daemon->bound(false)->send($this, 'POST', "/daemon/v1/tasks/{$task->public_id}/heartbeat", $heartbeat)->assertOk();
    expect($legacyHb->json())->not->toHaveKey('serverId');
});

test('a bound enrollment response verifies against the enroll request', function (): void {
    $token = resolve(CreateEnrollment::class)
        ->handle($this->server->team, new CreateEnrollmentData(['runtime']), null, AuditActor::system())
        ->token;
    $daemon = new FakeDaemon(random_bytes(32))->bound();

    $response = $daemon->send($this, 'POST', '/daemon/v1/enroll', $daemon->enrollBody($token))->assertCreated();

    expect($daemon->lastBinding['keyId'] ?? null)->toBe('enroll')
        ->and(ResponseSignature::verifyBound((string) $response->headers->get('X-LR-Signature'), (string) $response->getContent(), $daemon->lastBinding ?? [], $this->keys))->toBeTrue()
        ->and(ResponseSignature::verify((string) $response->headers->get('X-LR-Signature'), (string) $response->getContent(), $this->keys))->toBeFalse();
});

test('transfer chunks are never served to a daemon that does not bind responses', function (): void {
    $response = $this->daemon->send($this, 'GET', '/daemon/v1/transfers/dtr_01J9Z8X7W6V5T4S3R2Q1P0N9MK/chunks/0');

    $response->assertStatus(426)->assertJsonPath('error', 'response_binding_required');
    expect($response->headers->has('X-LR-Signature'))->toBeFalse();
});
