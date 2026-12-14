<?php

declare(strict_types=1);

use App\Data\Protocol\V1\WorkloadSpec;
use App\Drivers\DatabaseEngines\Meilisearch;
use App\Enums\DaemonFeature;
use App\Enums\NodeStateField;
use App\Services\NodeStates\NodeStateValidator;
use Tests\Support\ProtocolSchemas;

// Meilisearch services (D161): WorkloadSpec.meilisearch survives the PHP
// mirror, the fixture passes the dashboard's validator, and the key uids the
// driver renders are the fixture's (launchroomd creates keys under them).
test('a meilisearch workload round-trips through WorkloadSpec and the fixture passes the validator', function (): void {
    $fixture = (string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/node-state.meilisearch.json');
    $wire = json_decode($fixture, false)->workloads[0];
    $spec = WorkloadSpec::fromProtocol($wire);

    expect($spec->meilisearch)->toBe(['port' => 7700, 'masterKeyEnv' => 'MEILI_MASTER_KEY', 'keys' => Meilisearch::keys()])
        ->and($spec->toProtocol()['meilisearch'] ?? null)->toBe(json_decode($fixture, true)['workloads'][0]['meilisearch'])
        ->and(resolve(NodeStateValidator::class)->problems($fixture))->toBe([])
        ->and(NodeStateField::WorkloadMeilisearch->feature())->toBe(DaemonFeature::Meilisearch);
});
