<?php

declare(strict_types=1);

use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\FlyToml;
use App\Support\Imports\ConfigFiles\FlyTomlConfig;
use App\Support\Imports\ConfigFiles\FlyTomlMount;

/*
| docs/25 §2.4: fly.toml parsed for the build, the release command, [env],
| process groups, the HTTP service with its health check and mounts.
*/

it('reads the parts of fly.toml launchroom keeps', function (): void {
    $config = FlyToml::parse((string) file_get_contents(__DIR__.'/../../../Fixtures/imports/fly/repo/acme/web/fly.toml'));

    expect($config->app)->toBe('acme-web')
        ->and([$config->dockerfile, $config->target, $config->image, $config->buildpacks])->toBe(['Dockerfile.production', 'runtime', null, false])
        ->and($config->releaseCommand)->toBe('bin/rails db:migrate')
        ->and($config->env)->toBe(['APP_ENV' => 'production', 'LOG_LEVEL' => 'info', 'RAILS_LOG_TO_STDOUT' => '1', 'TZ' => 'Europe/Berlin'])
        ->and($config->command('worker'))->toBe('bin/jobs --queue default')
        ->and([$config->internalPort, $config->httpProcesses, $config->healthPath])->toBe([8080, ['app'], '/healthz'])
        ->and([$config->serves('app'), $config->serves('worker')])->toBe([true, false])
        ->and($config->notes)->toHaveCount(1)
        ->and($config->notes[0])->toContain('/assets/');
});

it('reads services, both mounts forms and buildpacks', function (): void {
    $config = FlyToml::parse(<<<'TOML'
        app = "shop"

        [build]
          builder = "paketobuildpacks/builder:base"

        [mounts]
          source = "data"
          destination = "/data"

        [[services]]
          internal_port = 3000
          processes = ["web"]

          [[services.http_checks]]
            path = "/up"
        TOML);

    expect($config->buildpacks)->toBeTrue()
        ->and($config->mounts)->toEqual([new FlyTomlMount('data', '/data')])
        ->and([$config->internalPort, $config->httpProcesses, $config->healthPath])->toBe([3000, ['web'], '/up'])
        ->and($config->serves('web'))->toBeTrue();

    $list = FlyToml::parse("[[mounts]]\nsource = \"a\"\ndestination = \"/a\"\nprocesses = [\"app\"]\n[[mounts]]\nsource = \"b\"\n");
    expect($list->mounts)->toEqual([new FlyTomlMount('a', '/a', ['app'])]);
});

it('refuses a file it can’t read', function (string $content): void {
    expect(fn (): FlyTomlConfig => FlyToml::parse($content))->toThrow(ConfigFileInvalid::class);
})->with([
    'invalid' => ['[build'],
    'too large' => [str_repeat('# x'.PHP_EOL, 30000)],
]);
