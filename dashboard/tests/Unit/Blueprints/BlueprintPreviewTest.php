<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintBuild;
use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\BlueprintServicePreviewData;
use App\Data\Blueprints\ProjectBlueprint;
use App\Enums\ServiceKind;
use App\Support\Blueprints\BlueprintPreview;

/*
| The preview's groups are the canvas groups (features/canvas/groups.ts):
| a service without an address lands in Internal, never in a group the
| canvas doesn't draw.
*/

test('services without an address are in the Internal group the canvas draws', function (): void {
    $preview = BlueprintPreview::of(new ProjectBlueprint(name: 'shop', services: [
        new BlueprintService('web', 'web', ServiceKind::Image, image: 'nginx:1', port: 80, public: true),
        new BlueprintService('worker', 'worker', ServiceKind::Image, image: 'busybox:1'),
    ]));

    expect(array_map(fn (BlueprintServicePreviewData $service): string => $service->group, $preview->services))->toBe(['public', 'internal']);
});

test('an app from a plain git repository shows the git mark, not GitHub’s', function (): void {
    $preview = BlueprintPreview::of(new ProjectBlueprint(name: 'notes', services: [
        new BlueprintService('worker', 'notes-worker', ServiceKind::App, build: new BlueprintBuild(repository: 'gir_01M97WZY32ER3NY127DHNC983N')),
        new BlueprintService('web', 'notes-web', ServiceKind::App, build: new BlueprintBuild(repository: 'ghr_01M97WZY32ER3NY127DHNC983N')),
        new BlueprintService('api', 'api', ServiceKind::App, build: new BlueprintBuild),
    ]));

    expect(array_map(fn (BlueprintServicePreviewData $service): string => $service->logo, $preview->services))->toBe(['git', 'github', 'github']);
});
