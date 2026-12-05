<?php

declare(strict_types=1);

use App\Enums\DeploymentFailureClass;
use App\Support\Deployments\Failures\FailureCatalogue;
use App\Support\Deployments\Failures\FailureDocs;

/*
| Every failure the catalogue explains links to the docs page that says
| more (D118), and a failure it doesn't know gets its class's page.
*/

test('every catalogue entry has a docs page with an anchor', function (): void {
    $missing = array_values(array_filter(FailureCatalogue::keys(), static fn (string $key): bool => FailureDocs::forKey($key) === null));

    expect($missing)->toBe([]);

    foreach (FailureCatalogue::keys() as $key) {
        expect(FailureDocs::forKey($key))->toMatch('/^(troubleshooting|projects)\/[a-z-]+#[a-z0-9-]+$/');
    }
});

test('the docs map names no entry the catalogue lacks', function (): void {
    expect(array_diff(array_keys(FailureDocs::all()), FailureCatalogue::keys()))->toBe([]);
});

test('every failure class has a page', function (DeploymentFailureClass $class): void {
    expect(FailureDocs::forClass($class))->toMatch('/^(troubleshooting|projects)\/[a-z-]+(#[a-z0-9-]+)?$/');
})->with(DeploymentFailureClass::cases());
