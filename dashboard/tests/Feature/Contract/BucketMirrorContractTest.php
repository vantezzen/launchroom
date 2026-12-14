<?php

declare(strict_types=1);

use App\Data\Protocol\V1\BucketMirrorSpec;
use App\Data\Protocol\V1\BucketMirrorStatus;
use App\Data\Protocol\V1\Report;
use App\Enums\Buckets\BucketMirrorState;
use App\Services\NodeStates\NodeStateValidator;
use Tests\Support\ProtocolSchemas;

// Standby copies of Bucket services (D160) survive the PHP mirror both
// ways, and the dashboard's validator agrees with launchroomd's fixtures.
test('bucket mirrors round-trip through BucketMirrorSpec and the fixtures pass the validator', function (): void {
    $fixture = (string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/node-state.bucket-mirror.json');
    $mirrors = json_decode($fixture, false)->bucketMirrors;

    $encoded = json_decode((string) json_encode(array_map(static fn (object $wire): array => BucketMirrorSpec::fromProtocol($wire)->toProtocol(), $mirrors)), true);

    expect($encoded)->toEqual(json_decode($fixture, true)['bucketMirrors'])
        ->and(resolve(NodeStateValidator::class)->problems($fixture))->toBe([])
        ->and(resolve(NodeStateValidator::class)->problems((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/node-state.bucket-standby.json')))->toBe([]);

    $flags = new BucketMirrorSpec('sin_01J9Z8X7W6V5T4S3R2Q1P0N9N5', 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N8', '100.64.0.8:31004', 'srv_01J9Z8X7W6V5T4S3R2Q1P0N9MZ', '1m', true, 1240);
    expect($flags->toProtocol())->toMatchArray(['reclaim' => true, 'approvedDeletes' => 1240]);
});

test('the validator refuses a mirror of an unknown workload, to this server, or with a short interval', function (): void {
    $state = json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/node-state.bucket-mirror.json'), true);
    $state['bucketMirrors'][] = $state['bucketMirrors'][0];
    $state['bucketMirrors'][0]['interval'] = '2h';
    unset($state['workloads'][0]['buckets']);

    $problems = implode("\n", array_map(strval(...), resolve(NodeStateValidator::class)->problems((string) json_encode($state))));

    expect($problems)
        ->toContain('bucketMirrors[0].interval: must be between 30s and 1h')
        ->toContain('bucketMirrors.id')
        ->toContain('has no buckets');
});

test('a report\'s bucket mirrors are read with their states and counts', function (): void {
    $report = Report::validateAndCreate(json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/report.bucket-mirrors.json'), true));
    $mirrors = $report->bucketMirrors;

    expect($mirrors)->toBeArray()->toHaveCount(3)
        ->and($mirrors[0])->toBeInstanceOf(BucketMirrorStatus::class)
        ->and($mirrors[0]->state)->toBe(BucketMirrorState::Idle)
        ->and($mirrors[0]->objects)->toBe(5120)
        ->and($mirrors[1]->guard)->toBeTrue()
        ->and($mirrors[1]->pendingDeletes)->toBe(1240)
        ->and($mirrors[2]->state)->toBe(BucketMirrorState::Failing)
        ->and($mirrors[2]->reclaimed)->toBe(3)
        ->and($mirrors[2]->error)->toStartWith('can\'t reach the copy');
});
