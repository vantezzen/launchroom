<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Heroku;

use App\Data\Imports\SourceBuild;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\SourceBuilder;
use App\Enums\VariableType;
use App\Support\Imports\ConfigFiles\AppJson;
use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\HerokuYml;
use App\Support\Imports\ConfigFiles\Procfile;
use App\Support\Imports\SealedValues;

/**
 * What a Heroku app's repository adds to its services (docs/25 §2.2):
 * the `release` command and missing process commands from the Procfile,
 * Docker builds and commands from heroku.yml, and review app values from
 * app.json (as preview values). Applies to every service of the app the
 * picked service belongs to. A file launchroom can't read is a warning.
 */
final readonly class HerokuRepositoryConfig
{
    public const array FILES = [Procfile::FILE, HerokuYml::FILE, AppJson::FILE];

    public function __construct(
        private SealedValues $values,
    ) {}

    /**
     * @param  array<string, string>  $files
     */
    public function apply(SourceInventory $inventory, string $serviceRef, array $files): void
    {
        $app = explode('/', explode('@', $serviceRef, 2)[0], 2)[0];
        $services = [];

        foreach ($inventory->projects as $project) {
            foreach ($project->environments as $environment) {
                foreach ($environment->services as $service) {
                    if (str_starts_with($service->ref, $app.'/')) {
                        $services[] = $service;
                    }
                }
            }
        }

        if ($services === []) {
            return;
        }

        $name = $services[0]->name;
        $procfile = $this->parse($inventory, $files, Procfile::FILE, Procfile::parse(...));
        $yml = $this->parse($inventory, $files, HerokuYml::FILE, HerokuYml::parse(...));
        $json = $this->parse($inventory, $files, AppJson::FILE, AppJson::parse(...));

        foreach ($services as $service) {
            $type = self::type($service->ref);
            $web = $type === 'web';

            if ($yml instanceof HerokuYml && $yml->dockerfile($type) !== null) {
                $service->build = new SourceBuild(SourceBuilder::Dockerfile, dockerfile: $yml->dockerfile($type));
                $service->start ??= $yml->run[$type] ?? null;
            }

            $service->start ??= $procfile?->command($type);

            if ($web) {
                $service->release ??= $yml instanceof HerokuYml && $yml->release !== null ? $yml->release : $procfile?->release();
            }

            if ($web && $json instanceof AppJson && ! str_contains($service->ref, '@')) {
                $this->review($inventory, $service, $json, $name);
            }
        }
    }

    /**
     * Review app values of app.json as preview values (the pipeline's own
     * review config vars, read from the API, win).
     */
    private function review(SourceInventory $inventory, SourceService $service, AppJson $json, string $name): void
    {
        $previews = array_map(static fn (SourceVariable $variable): string => $variable->key, array_filter($service->variables, static fn (SourceVariable $variable): bool => $variable->preview));
        $generated = [];

        foreach ($json->reviewVariables() as $key => $variable) {
            if ($variable->generator === 'secret') {
                $generated[] = $key;

                continue;
            }

            if ($variable->value === null || in_array($key, $previews, true)) {
                continue;
            }

            $service->variables[] = new SourceVariable(key: $key, value: $this->values->seal($variable->value), secret: VariableType::suggestFor($key) === VariableType::Secret, preview: true);
        }

        if ($generated !== []) {
            $inventory->warnings[] = 'app.json of '.$name.' has Heroku generate '.implode(', ', $generated).' for review apps; launchroom’s previews keep the value production has.';
        }

        foreach (array_intersect_key([...$json->scripts, ...$json->reviewScripts], ['postdeploy' => true, 'pr-predestroy' => true]) as $script => $command) {
            $inventory->warnings[] = "app.json of {$name} runs {$script} (`{$command}`) for review apps at Heroku; launchroom doesn’t run it. Add it to the release command if previews need it.";
        }

        if ($json->ignored !== []) {
            $inventory->warnings[] = 'app.json of '.$name.' names variables launchroom can’t use as keys: '.implode(', ', $json->ignored).'.';
        }
    }

    /**
     * @template T of object
     *
     * @param  array<string, string>  $files
     * @param  callable(string): T  $parse
     * @return T|null
     */
    private function parse(SourceInventory $inventory, array $files, string $file, callable $parse): ?object
    {
        if (! isset($files[$file])) {
            return null;
        }

        try {
            return $parse($files[$file]);
        } catch (ConfigFileInvalid $e) {
            $inventory->warnings[] = $e->getMessage();

            return null;
        }
    }

    /** The process type of a service ref (`<app>/<type>` or `<app>/<type>@<other app>`). */
    public static function type(string $ref): string
    {
        return explode('/', explode('@', $ref, 2)[0], 2)[1] ?? 'web';
    }
}
