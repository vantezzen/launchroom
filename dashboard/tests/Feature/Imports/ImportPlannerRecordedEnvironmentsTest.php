<?php

declare(strict_types=1);

use App\Data\Imports\ImportChoices;
use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\PlannedLiteral;
use App\Enums\Imports\ImportSourceKind;
use App\Services\Imports\Readers\Coolify\CoolifyReader;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Tests\Support\ImportInventories;
use Tests\Support\RecordedSource;

/*
| Persistent environments from a real reader's inventory (docs/25 §3.5):
| Coolify keeps staging as separate resources with their own names and
| ids (acme-web-staging), matched to production by the name without the
| environment's name, with the evidence in a note.
*/

test('Coolify staging resources follow their production twins into a persistent environment', function (): void {
    RecordedSource::coolify();
    $values = new SealedValues;
    $inventory = resolve(CoolifyReader::class)->discover(new SourceConnection(ImportSourceKind::Coolify, 'coolify-test-token', RecordedSource::COOLIFY_URL), $values, RecordedSource::progress())->inventory;

    $result = ImportPlanner::plan($inventory, $values, new ImportChoices, ImportInventories::context());
    $staging = collect($result->plan->environments)->firstWhere('name', 'staging');

    expect($staging)->not->toBeNull();

    $notes = collect($staging->notes)->pluck('message')->implode(' ');
    $data = array_values(array_filter($result->plan->data, static fn (PlannedDataItem $item): bool => $item->environment === $staging->key));

    expect($notes)->toContain('acme-web-staging in staging is acme-web there (its name without “staging”)')
        ->and($notes)->toContain('acme-db-staging in staging is acme-db there')
        ->and($data)->toHaveCount(1)
        ->and($data[0]->service)->toBe(collect($result->plan->data)->firstWhere('environment', null)?->service)
        ->and(array_map(static fn (PlannedLiteral $literal): ?string => $literal->service, $staging->literals))->each->not->toBeNull()
        ->and(json_encode($result->plan))->not->toContain('dev-acme-secret-key-8b2f6e0d4c1a');
});
