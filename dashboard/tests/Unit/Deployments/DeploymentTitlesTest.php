<?php

declare(strict_types=1);

use App\Data\Specs\ChangeItem;
use App\Enums\ChangeEffect;
use App\Enums\ChangeKind;
use App\Enums\PromotionClass;
use App\Support\Deployments\DeploymentTitles;

/*
| A deployment's title says what changed (D118): never "Configuration
| change" when launchroom knows the change.
*/

function dtItem(string $path, string $label, ChangeKind $kind = ChangeKind::Changed): ChangeItem
{
    return new ChangeItem($path, $kind, ChangeEffect::Restart, PromotionClass::Structural, $label, 'svc_web');
}

test('titles name the change', function (array $items, bool $first, ?string $title): void {
    expect(DeploymentTitles::forChanges($items, $first))->toBe($title);
})->with([
    'first deploy' => [[], true, 'First deploy'],
    'a new service' => [[dtItem('services.svc_web', 'web: new app service', ChangeKind::Added)], false, 'First deploy'],
    'one variable added' => [[dtItem('services.svc_web.variables.var_1', 'web: variable GREETING added', ChangeKind::Added)], false, 'GREETING added'],
    'one variable removed' => [[dtItem('services.svc_web.variables.var_1', 'web: variable GREETING removed', ChangeKind::Removed)], false, 'GREETING removed'],
    'a connection variable' => [[dtItem('services.svc_web.connectionVariables.var_1', 'web: connection variable DATABASE_URL added', ChangeKind::Added)], false, 'DATABASE_URL added'],
    'a connection to a database' => [[
        dtItem('connections.con_1', 'Connection web → postgres added', ChangeKind::Added),
        dtItem('services.svc_web.connectionVariables.var_1', 'web: connection variable DATABASE_URL added', ChangeKind::Added),
    ], false, 'Connection web → postgres added'],
    'a setting' => [[dtItem('services.svc_web.deploy.startCommand', 'web: startCommand')], false, 'Start command changed'],
    'a build setting' => [[dtItem('services.svc_web.build.dockerfilePath', 'web: build dockerfilePath')], false, 'Build dockerfile path changed'],
    'turned on' => [[dtItem('services.svc_web.enabled', 'web: enabled')], false, 'Turned on'],
    'a domain' => [[dtItem('services.svc_web.domains.d1', 'web: domain shop.example.com added', ChangeKind::Added)], false, 'Domain shop.example.com added'],
    'three variables' => [[
        dtItem('services.svc_web.variables.var_1', 'web: variable A added', ChangeKind::Added),
        dtItem('services.svc_web.variables.var_2', 'web: variable B changed'),
        dtItem('services.svc_web.variables.var_3', 'web: variable C removed', ChangeKind::Removed),
    ], false, '3 variables changed'],
    'variables and settings' => [[
        dtItem('services.svc_web.variables.var_1', 'web: variable A added', ChangeKind::Added),
        dtItem('services.svc_web.deploy.port', 'web: port'),
        dtItem('services.svc_web.scaling.replicas', 'web: replicas'),
    ], false, '1 variable and 2 settings changed'],
    'nothing of its own (a reference changed)' => [[], false, null],
]);
