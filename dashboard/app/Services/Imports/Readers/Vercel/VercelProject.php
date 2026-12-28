<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Vercel;

use App\Data\Imports\SourceBuild;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceSchedule;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Data\Services\CronRequest;
use App\Data\Services\CronRequestHeader;
use App\Enums\CronRequestMethod;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Services\Imports\Readers\Support\HostedDatabases;
use App\Services\Imports\Readers\Support\SourceValues;
use App\Support\Imports\ConfigFiles\HostedRouting;
use App\Support\Imports\ConfigFiles\VercelConfig;
use App\Support\Imports\SealedValues;

/**
 * One Vercel project as a SourceProject (docs/25 §2.3): the app (a server
 * for server presets, static files otherwise, "can't import" for functions
 * without a server), production and preview values, Marketplace databases
 * found through the variables, domains with their redirects, headers and
 * the Vercel DNS records, crons as request-path crons, and each custom
 * environment as a lasting environment. Values are sealed as they are read.
 */
final readonly class VercelProject
{
    /** Vercel's own addresses. */
    public const string GENERATED_SUFFIX = '.vercel.app';

    /** Output folders launchroom's static build finds by itself. */
    private const array COMMON_OUTPUT = ['dist', 'build', 'public', 'out', '_site', '.output/public', 'www'];

    public function __construct(
        private SealedValues $values,
    ) {}

    /**
     * The repository a project deploys from.
     *
     * @param  array<array-key, mixed>  $link
     */
    public static function git(array $link, ?string $rootDirectory, ?string $branch = null): ?SourceGit
    {
        $type = SourceValues::string($link, 'type') ?? '';
        $root = trim((string) $rootDirectory, '/');
        $production = $branch ?? SourceValues::string($link, 'productionBranch');

        [$provider, $repository] = match (true) {
            str_starts_with($type, 'github') => ['github', self::join(SourceValues::string($link, 'org'), SourceValues::string($link, 'repo'))],
            $type === 'gitlab' => ['gitlab', self::join(SourceValues::string($link, 'projectNamespace'), SourceValues::string($link, 'projectName'))],
            $type === 'bitbucket' => ['bitbucket', self::join(SourceValues::string($link, 'owner'), SourceValues::string($link, 'slug'))],
            default => [null, null],
        };

        return $provider === null || $repository === null ? null : new SourceGit($provider, $repository, $production, $root);
    }

    /**
     * @param  array<array-key, mixed>  $project  GET /v9/projects/{id}
     * @param  list<array<array-key, mixed>>  $envs  GET /v10/projects/{id}/env `envs`
     * @param  list<array<array-key, mixed>>  $domains  GET /v9/projects/{id}/domains `domains`
     * @param  array<array-key, mixed>|null  $deployment  GET /v13/deployments/{id} of production, when read
     * @param  array<string, list<string>>  $records  apex => record lines of zones Vercel hosts
     */
    public function build(array $project, array $envs, array $domains, ?array $deployment, array $records, ?VercelConfig $config): SourceProject
    {
        $id = SourceValues::string($project, 'id') ?? '';
        $name = SourceValues::string($project, 'name') ?? $id;
        $rows = $this->rows($envs);
        $production = $this->variables(array_filter($rows, static fn (array $row): bool => $row['gitBranch'] === null && $row['custom'] === [] && in_array('production', $row['target'], true)));
        $previews = $this->previews($rows, $production);
        $hints = [];

        foreach ($rows as $row) {
            if ($row['hint'] !== null) {
                $hints[$row['key']] = $row['hint'];
            }
        }

        $found = HostedDatabases::detect($production, $hints, $this->values);
        $service = $this->service($project, $rows, [...$production, ...$previews], $domains, $deployment, $records, $config, $found['notes']);

        $environments = [new SourceEnvironment('production', 'Production', true, [$service], $found['databases'])];

        foreach (SourceValues::rows($project, 'customEnvironments') as $custom) {
            $environment = $this->custom($custom, $service, $rows, $domains, $records, $hints, $project);

            if ($environment instanceof SourceEnvironment) {
                $environments[] = $environment;
            }
        }

        return new SourceProject($id, $name, $environments);
    }

    /**
     * @param  array<array-key, mixed>  $project
     * @param  list<array{id: ?string, key: string, value: ?string, readable: bool, secret: bool, target: list<string>, gitBranch: ?string, custom: list<string>, hint: array{storeId: string, type: string}|null, edgeConfig: bool}>  $rows
     * @param  list<SourceVariable>  $variables
     * @param  list<array<array-key, mixed>>  $domains
     * @param  array<array-key, mixed>|null  $deployment
     * @param  array<string, list<string>>  $records
     * @param  list<SourceUnsupported>  $notes
     */
    private function service(array $project, array $rows, array $variables, array $domains, ?array $deployment, array $records, ?VercelConfig $config, array $notes): SourceService
    {
        $id = SourceValues::string($project, 'id') ?? '';
        $framework = SourceValues::string($project, 'framework') ?? $config?->framework;
        [$kind, $unsupported] = $this->kind($framework, $deployment, $config);
        $notes = [...$unsupported, ...$notes];

        if ($framework === 'nextjs') {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, 'Incremental static regeneration and image optimization run inside next start here. Their cache is in the container, so it starts over with each deploy.');
        }

        if (($node = SourceValues::string($project, 'nodeVersion')) !== null && $kind !== null) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, "Vercel builds it with Node.js {$node}. launchroom takes the version from engines in package.json, .nvmrc or .node-version.");
        }

        $output = $config->outputDirectory ?? SourceValues::string($project, 'outputDirectory');

        if ($kind === SourceServiceKind::StaticSite && $output !== null && ! in_array(trim($output, '/'), self::COMMON_OUTPUT, true)) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, "Vercel serves the files in {$output}. launchroom’s static build finds the usual output folders; check the first deploy serves the right one.");
        }

        if (array_any($rows, static fn (array $row): bool => $row['edgeConfig'])) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::PlatformFeature, 'Its Edge Config stays on Vercel. The app keeps reading it with the EDGE_CONFIG value, which is copied.');
        }

        if (array_any($rows, static fn (array $row): bool => $row['key'] === 'BLOB_READ_WRITE_TOKEN' || str_starts_with($row['hint']['type'] ?? '', 'blob'))) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::PlatformFeature, 'Its Vercel Blob files stay on Vercel. The app keeps using them with BLOB_READ_WRITE_TOKEN, which is copied.');
        }

        $branchKeys = array_values(array_unique(array_map(static fn (array $row): string => $row['key'], array_filter($rows, static fn (array $row): bool => $row['gitBranch'] !== null))));

        if ($branchKeys !== []) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, 'Values for single preview branches ('.implode(', ', array_slice($branchKeys, 0, 3)).(count($branchKeys) > 3 ? ' and '.(count($branchKeys) - 3).' more' : '').') aren’t imported: previews here share one set of preview values.');
        }

        $development = array_values(array_unique(array_map(static fn (array $row): string => $row['key'], array_filter($rows, static fn (array $row): bool => $row['target'] === ['development']))));

        if ($development !== []) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, 'Development values ('.implode(', ', array_slice($development, 0, 3)).(count($development) > 3 ? ' and '.(count($development) - 3).' more' : '').') stay on Vercel: launchroom has no development environment. Pull them with vercel env pull when you need them locally.');
        }

        if (($config->legacyRoutes ?? 0) > 0) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::PathRouting, 'vercel.json uses the older routes list. Those rules aren’t imported; launchroom has no redirects, rewrites or headers for single paths.');
        }

        foreach ($config->notes ?? [] as $note) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, $note);
        }

        $routes = HostedRouting::translate([...$config->redirects ?? [], ...$config->rewrites ?? []], $config->headers ?? [], $this->hostnames($domains), 'Vercel');
        $notes = [...$notes, ...$routes->unsupported];

        return new SourceService(
            ref: $id,
            name: SourceValues::string($project, 'name') ?? $id,
            kind: $kind ?? SourceServiceKind::App,
            git: self::git(SourceValues::object($project, 'link'), SourceValues::string($project, 'rootDirectory')),
            build: new SourceBuild(
                builder: $kind === SourceServiceKind::StaticSite ? SourceBuilder::StaticFiles : SourceBuilder::Auto,
                installCommand: $config->installCommand ?? SourceValues::string($project, 'installCommand'),
                buildCommand: $config->buildCommand ?? SourceValues::string($project, 'buildCommand'),
            ),
            tasks: $this->crons($project, $config, $variables),
            domains: $this->domains($domains, null, $records, $routes->redirects, $routes->headers),
            variables: $variables,
            unsupported: $notes,
        );
    }

    /**
     * What a project's vercel.json adds to a service read without it (its
     * repository was picked after discovery, docs/25 §2.3): build commands,
     * the notes, response headers and host redirects of its domains, its
     * crons, and functions without a server. The same rules as build() with
     * the file at hand; the project's own API values (crons, commands) win.
     */
    public function applyConfig(SourceService $service, VercelConfig $config): void
    {
        $notes = $service->unsupported;

        if (($config->functions !== [] && $service->kind === SourceServiceKind::StaticSite) && VercelFrameworks::server($config->framework) !== true) {
            $examples = implode(', ', array_slice(array_keys($config->functions), 0, 3));
            $notes[] = new SourceUnsupported(UnsupportedFeature::Serverless, "Its pages call Vercel Functions ({$examples}), which run only on Vercel. Put them behind a server to import it.");
        }

        $build = $service->build ?? new SourceBuild;
        $service->build = new SourceBuild(
            builder: $build->builder,
            dockerfile: $build->dockerfile,
            target: $build->target,
            installCommand: $config->installCommand ?? $build->installCommand,
            buildCommand: $config->buildCommand ?? $build->buildCommand,
        );

        if ($service->kind === SourceServiceKind::StaticSite && $config->outputDirectory !== null && ! in_array(trim($config->outputDirectory, '/'), self::COMMON_OUTPUT, true)) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, "Vercel serves the files in {$config->outputDirectory}. launchroom’s static build finds the usual output folders; check the first deploy serves the right one.");
        }

        if ($config->legacyRoutes > 0) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::PathRouting, 'vercel.json uses the older routes list. Those rules aren’t imported; launchroom has no redirects, rewrites or headers for single paths.');
        }

        foreach ($config->notes as $note) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, $note);
        }

        $routes = HostedRouting::translate([...$config->redirects, ...$config->rewrites], $config->headers, array_map(static fn (SourceDomain $domain): string => $domain->hostname, $service->domains), 'Vercel');

        foreach ($service->domains as $domain) {
            $domain->redirectTo ??= isset($routes->redirects[$domain->hostname]) ? strtolower($routes->redirects[$domain->hostname]) : null;

            if (! $domain->generated && $domain->headers === []) {
                $domain->headers = $routes->headers;
            }
        }

        if ($service->tasks === []) {
            $service->tasks = $this->crons([], $config, $service->variables);
        }

        // A second pick of the same repository reads the files again: each note once.
        $kept = [];

        foreach ([...$notes, ...$routes->unsupported] as $note) {
            $kept[$note->kind->value.'|'.$note->detail] ??= $note;
        }

        $service->unsupported = array_values($kept);
    }

    /**
     * What the project builds: a server, static files, or nothing launchroom
     * can run (functions without a server), with the reason.
     *
     * @param  array<array-key, mixed>|null  $deployment
     * @return array{SourceServiceKind|null, list<SourceUnsupported>}
     */
    private function kind(?string $framework, ?array $deployment, ?VercelConfig $config): array
    {
        $lambdas = $deployment === null ? [] : SourceValues::rows($deployment, 'lambdas');
        $paths = [];

        foreach ($lambdas as $lambda) {
            foreach (SourceValues::rows($lambda, 'output') as $output) {
                if (($path = SourceValues::string($output, 'path')) !== null) {
                    $paths[] = $path;
                }
            }

            if (SourceValues::rows($lambda, 'output') === [] && ($entry = SourceValues::string($lambda, 'entrypoint')) !== null) {
                $paths[] = $entry;
            }
        }

        $middleware = array_values(array_filter($paths, static fn (string $path): bool => in_array(trim($path, '/'), ['middleware', '_middleware'], true)));
        $functions = array_values(array_diff($paths, $middleware));
        $declared = array_keys($config->functions ?? []);
        $hasFunctions = $functions !== [] || $declared !== [];
        $examples = implode(', ', array_slice($functions !== [] ? $functions : $declared, 0, 3));
        $notes = $middleware === [] ? [] : [new SourceUnsupported(UnsupportedFeature::Middleware, 'Its Edge Middleware doesn’t run here: static files are served as they are.')];
        $server = VercelFrameworks::server($framework);

        if ($server === true || ($framework !== null && $server === null && $lambdas !== [])) {
            $adapter = VercelFrameworks::ADAPTERS[$framework] ?? null;

            return [SourceServiceKind::App, $adapter === null || ($framework === 'astro' && $lambdas === []) ? [] : [new SourceUnsupported(UnsupportedFeature::Other, $adapter)]];
        }

        if ($hasFunctions) {
            $reason = $framework === null
                ? "It runs only as Vercel Functions ({$examples}) with no server of its own. Put them behind a server (Express, Hono, FastAPI) to import it."
                : "Its pages call Vercel Functions ({$examples}), which run only on Vercel. Put them behind a server to import it.";

            return [null, [new SourceUnsupported(UnsupportedFeature::Serverless, $reason)]];
        }

        if ($framework === null && $deployment === null) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, 'Vercel has no production deployment to check, so it comes over as a static site. Vercel Functions it may have don’t come along.');
        }

        return [SourceServiceKind::StaticSite, $notes];
    }

    /**
     * @param  array<array-key, mixed>  $project
     * @param  list<SourceVariable>  $variables
     * @return list<SourceSchedule>
     */
    private function crons(array $project, ?VercelConfig $config, array $variables): array
    {
        $crons = SourceValues::object($project, 'crons');
        $definitions = [];

        foreach (SourceValues::rows($crons, 'definitions') as $definition) {
            $path = SourceValues::string($definition, 'path');
            $schedule = SourceValues::string($definition, 'schedule');

            if ($path !== null && $schedule !== null) {
                $definitions[] = ['path' => $path, 'schedule' => $schedule];
            }
        }

        $definitions = $definitions === [] ? ($config->crons ?? []) : $definitions;
        $enabled = ($crons['disabledAt'] ?? null) === null;
        $secret = array_any($variables, static fn (SourceVariable $variable): bool => $variable->key === 'CRON_SECRET' && ! $variable->preview);
        $tasks = [];

        foreach ($definitions as $definition) {
            $request = new CronRequest(
                path: $definition['path'],
                method: CronRequestMethod::Get,
                headers: $secret ? [new CronRequestHeader(CronRequest::BEARER_SECRET_HEADER, CronRequest::BEARER_SECRET_VALUE)] : [],
            );
            $tasks[] = new SourceSchedule(
                name: $this->cronName($definition['path']),
                command: $request->label(),
                cron: $definition['schedule'],
                enabled: $enabled,
                request: $request,
            );
        }

        return $tasks;
    }

    /**
     * A Vercel cron has no name: the last segment of its path names it
     * (`/api/cron/sync-inventory` → `sync-inventory`), as people call it.
     */
    private function cronName(string $path): string
    {
        $segments = array_values(array_filter(explode('/', (string) parse_url($path, PHP_URL_PATH)), static fn (string $segment): bool => $segment !== ''));
        $name = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(end($segments) ?: '')), '-');

        return $name === '' ? 'cron' : $name;
    }

    /**
     * @param  list<array<array-key, mixed>>  $domains
     * @param  array<string, list<string>>  $records
     * @param  array<string, string>  $redirects  hostname => target, from vercel.json
     * @param  array<string, string>  $headers
     * @return list<SourceDomain>
     */
    private function domains(array $domains, ?string $environment, array $records, array $redirects, array $headers): array
    {
        $out = [];

        foreach ($domains as $domain) {
            $hostname = strtolower(SourceValues::string($domain, 'name') ?? '');

            if ($hostname === '' || SourceValues::string($domain, 'gitBranch') !== null || SourceValues::string($domain, 'customEnvironmentId') !== $environment) {
                continue;
            }

            $generated = str_ends_with($hostname, self::GENERATED_SUFFIX);
            $apex = strtolower(SourceValues::string($domain, 'apexName') ?? '');
            $name = $apex === '' || $hostname === $apex ? '@' : substr($hostname, 0, -strlen($apex) - 1);
            $redirect = SourceValues::string($domain, 'redirect') ?? ($redirects[$hostname] ?? null);

            $out[] = new SourceDomain(
                hostname: $hostname,
                generated: $generated,
                redirectTo: $redirect === null ? null : strtolower($redirect),
                dnsAtSource: isset($records[$apex]),
                headers: $generated ? [] : $headers,
                sourceRecords: array_values(array_filter($records[$apex] ?? [], static fn (string $line): bool => (explode(' ', $line)[1] ?? '') === $name)),
            );
        }

        return $out;
    }

    /**
     * @param  list<array<array-key, mixed>>  $domains
     * @return list<string>
     */
    private function hostnames(array $domains): array
    {
        return array_values(array_filter(array_map(static fn (array $domain): string => strtolower(SourceValues::string($domain, 'name') ?? ''), $domains), static fn (string $name): bool => $name !== ''));
    }

    /**
     * A custom environment (staging) as a lasting environment with the
     * same app built from its branch and the values that target it.
     *
     * @param  array<array-key, mixed>  $custom
     * @param  list<array{id: ?string, key: string, value: ?string, readable: bool, secret: bool, target: list<string>, gitBranch: ?string, custom: list<string>, hint: array{storeId: string, type: string}|null, edgeConfig: bool}>  $rows
     * @param  list<array<array-key, mixed>>  $domains
     * @param  array<string, list<string>>  $records
     * @param  array<string, array{storeId: string, type: string}>  $hints
     * @param  array<array-key, mixed>  $project
     */
    private function custom(array $custom, SourceService $production, array $rows, array $domains, array $records, array $hints, array $project): ?SourceEnvironment
    {
        $id = SourceValues::string($custom, 'id');

        if ($id === null || SourceValues::string($custom, 'type') === 'development') {
            return null;
        }

        $matcher = SourceValues::object($custom, 'branchMatcher');
        $branch = SourceValues::string($matcher, 'type') === 'equals' ? SourceValues::string($matcher, 'pattern') : null;
        $variables = $this->variables(array_filter($rows, static fn (array $row): bool => in_array($id, $row['custom'], true)));
        $found = HostedDatabases::detect($variables, $hints, $this->values, '@'.$id);
        $git = $production->git instanceof SourceGit ? self::git(SourceValues::object($project, 'link'), SourceValues::string($project, 'rootDirectory'), $branch ?? $production->git->branch) : null;

        $service = new SourceService(
            ref: $production->ref.'@'.$id,
            name: $production->name,
            kind: $production->kind,
            git: $git,
            build: $production->build,
            domains: $this->domains($domains, $id, $records, [], []),
            variables: $variables,
            unsupported: array_values(array_filter($production->unsupported, static fn (SourceUnsupported $note): bool => $note->kind->blocksImport())),
        );

        return new SourceEnvironment($id, SourceValues::string($custom, 'slug') ?? $id, false, [$service], $found['databases']);
    }

    /**
     * The project's variables as rows, values sealed; Vercel's system
     * variables (VERCEL_URL, …) are left out, launchroom sets its own.
     *
     * @param  list<array<array-key, mixed>>  $envs
     * @return list<array{id: ?string, key: string, value: ?string, readable: bool, secret: bool, target: list<string>, gitBranch: ?string, custom: list<string>, hint: array{storeId: string, type: string}|null, edgeConfig: bool}>
     */
    private function rows(array $envs): array
    {
        $rows = [];

        foreach ($envs as $env) {
            $key = SourceValues::string($env, 'key');
            $type = SourceValues::string($env, 'type') ?? 'encrypted';

            if ($key === null || $type === 'system' || ($env['system'] ?? false) === true) {
                continue;
            }

            $raw = is_string($env['value'] ?? null) ? $env['value'] : null;
            $readable = $raw !== null
                && ! in_array($type, ['secret', 'sensitive'], true)
                && SourceValues::string($env, 'visibility') !== 'secret'
                && ($type !== 'encrypted' || ($env['decrypted'] ?? true) !== false);
            $target = $env['target'] ?? [];
            $target = is_string($target) ? [$target] : (is_array($target) ? array_values(array_filter($target, is_string(...))) : []);
            $hint = SourceValues::object($env, 'contentHint');
            $store = SourceValues::string($hint, 'storeId');
            $hintType = SourceValues::string($hint, 'type');

            $rows[] = [
                'id' => SourceValues::string($env, 'id'),
                'key' => $key,
                'value' => $readable ? $this->values->seal($raw) : null,
                'readable' => $readable,
                'secret' => $type !== 'plain',
                'target' => $target,
                'gitBranch' => SourceValues::string($env, 'gitBranch'),
                'custom' => array_values(array_filter(is_array($env['customEnvironmentIds'] ?? null) ? $env['customEnvironmentIds'] : [], is_string(...))),
                'hint' => $store !== null && $hintType !== null ? ['storeId' => $store, 'type' => $hintType] : null,
                'edgeConfig' => SourceValues::string($env, 'edgeConfigId') !== null || $key === 'EDGE_CONFIG',
            ];
        }

        return $rows;
    }

    /**
     * @param  array<array-key, array{id: ?string, key: string, value: ?string, readable: bool, secret: bool, target: list<string>, gitBranch: ?string, custom: list<string>, hint: array{storeId: string, type: string}|null, edgeConfig: bool}>  $rows
     * @return list<SourceVariable>
     */
    private function variables(array $rows, bool $preview = false): array
    {
        $variables = [];

        foreach ($rows as $row) {
            $variables[$row['key']] = new SourceVariable(
                key: $row['key'],
                value: $row['value'],
                readable: $row['readable'],
                secret: $row['secret'],
                preview: $preview,
            );
        }

        return array_values($variables);
    }

    /**
     * Preview values that differ from production's (a value both share
     * needs no preview row).
     *
     * @param  list<array{id: ?string, key: string, value: ?string, readable: bool, secret: bool, target: list<string>, gitBranch: ?string, custom: list<string>, hint: array{storeId: string, type: string}|null, edgeConfig: bool}>  $rows
     * @param  list<SourceVariable>  $production
     * @return list<SourceVariable>
     */
    private function previews(array $rows, array $production): array
    {
        $byKey = [];

        foreach ($production as $variable) {
            $byKey[$variable->key] = $variable;
        }

        $previews = array_filter($rows, function (array $row) use ($byKey): bool {
            if ($row['gitBranch'] !== null || $row['custom'] !== [] || ! in_array('preview', $row['target'], true) || in_array('production', $row['target'], true)) {
                return false;
            }

            $twin = $byKey[$row['key']] ?? null;

            return ! $twin instanceof SourceVariable || ! $twin->readable || ! $row['readable'] || $this->values->reveal($twin->value) !== $this->values->reveal($row['value']);
        });

        return $this->variables($previews, preview: true);
    }

    private static function join(?string $owner, ?string $name): ?string
    {
        return $owner === null || $name === null ? null : $owner.'/'.$name;
    }
}
