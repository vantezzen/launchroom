<?php

declare(strict_types=1);

use App\Data\Deployments\DeploymentPlanData;

test('a deployment repeats only warnings that part of the app is missing (D185)', function (): void {
    $plan = DeploymentPlanData::from(['summary' => ['builder' => 'railpack', 'builderReason' => 'railpack', 'warnings' => [
        ['code' => 'standalone-off', 'message' => 'Set output.'],
        ['code' => 'functions-not-run', 'message' => 'These functions won\'t run here: api/contact.ts.'],
    ]]]);

    expect($plan->missingParts())->toBe(['These functions won\'t run here: api/contact.ts.'])
        ->and((new DeploymentPlanData)->missingParts())->toBe([]);
});
