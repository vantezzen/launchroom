<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Netlify;

use App\Data\Imports\DataAccess;
use App\Data\Imports\SourceBuild;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Services\Imports\Readers\Support\HostedDatabases;
use App\Services\Imports\Readers\Support\SourceValues;
use App\Support\Imports\ConfigFiles\HeaderRule;
use App\Support\Imports\ConfigFiles\HostedRouting;
use App\Support\Imports\ConfigFiles\NetlifyConfig;
use App\Support\Imports\ConfigFiles\PathRule;
use App\Support\Imports\SealedValues;

/**
 * One Netlify site as a SourceProject (docs/25 §2.3): a static site, or an
 * app when its framework renders on a server (Next.js, Remix, Nuxt, or
 * Astro and SvelteKit with server functions); production and deploy
 * preview values; Netlify Database and Neon/Supabase databases its
 * variables reach; the custom domain and aliases with the redirects and
 * headers its config files set. Functions, Edge Functions, Forms,
 * Identity, Blobs and scheduled functions are notes or "can't import",
 * depending on whether the site still works without them.
 */
final readonly class NetlifySite
{
    /** Netlify's own addresses. */
    public const string GENERATED_SUFFIX = '.netlify.app';

    /** Frameworks Netlify always runs with a server function (launchroom runs their Node server). */
    public const array SERVER = ['next', 'remix', 'react-router', 'nuxt', 'solid-start', 'hydrogen', 'tanstack-start', 'redwoodjs'];

    /** Frameworks that render on a server only with their Netlify adapter (otherwise static). */
    public const array EITHER = ['astro', 'sveltekit', 'gatsby', 'angular', 'qwik', 'analog'];

    /** Adapters to swap for a Node one. */
    public const array ADAPTERS = [
        'astro' => 'Astro builds for Netlify with @astrojs/netlify. Switch to @astrojs/node (standalone) so it runs as a server here.',
        'sveltekit' => 'SvelteKit builds for Netlify with adapter-netlify or adapter-auto. Switch to @sveltejs/adapter-node so it runs as a server here.',
        'remix' => 'Remix builds for Netlify with @netlify/remix-adapter. Switch to the Remix Node server (@remix-run/serve) so it runs here.',
    ];

    /** Variables Netlify sets for Netlify Database by itself. */
    public const array DATABASE_KEYS = ['NETLIFY_DB_URL', 'NETLIFY_DATABASE_URL'];

    /** Output folders launchroom's static build finds by itself. */
    private const array COMMON_OUTPUT = ['dist', 'build', 'public', 'out', '_site', '.output/public', 'www'];

    public function __construct(
        private SealedValues $values,
    ) {}

    /**
     * @param  array<array-key, mixed>  $settings  the site's `build_settings`
     */
    public static function git(array $settings): ?SourceGit
    {
        $provider = SourceValues::string($settings, 'provider');
        $repository = SourceValues::string($settings, 'repo_path');

        if ($provider === null || $repository === null || ! in_array($provider, ['github', 'gitlab', 'bitbucket'], true)) {
            return null;
        }

        return new SourceGit($provider, trim($repository, '/'), SourceValues::string($settings, 'repo_branch'), trim(SourceValues::string($settings, 'base') ?? '', '/'));
    }

    /**
     * The site's own domains: the custom domain and its aliases.
     *
     * @param  array<array-key, mixed>  $site
     * @return list<string>
     */
    public static function hostnames(array $site): array
    {
        $aliases = is_array($site['domain_aliases'] ?? null) ? array_filter($site['domain_aliases'], is_string(...)) : [];

        return array_values(array_unique(array_map(strtolower(...), array_filter([SourceValues::string($site, 'custom_domain'), ...$aliases], static fn (?string $name): bool => $name !== null && $name !== ''))));
    }

    /**
     * @param  array<array-key, mixed>  $site  GET /sites/{id}
     * @param  list<array<array-key, mixed>>  $env  GET /accounts/{id}/env?site_id=
     * @param  list<SourceVariable>  $shared  the team's variables
     * @param  list<array<array-key, mixed>>  $forms  GET /sites/{id}/forms
     * @param  string|null  $database  Netlify Database connection string
     * @param  bool  $owner  the connection string is the owner's (else read-only)
     * @param  array<string, list<string>>  $records  hostname => its records on Netlify DNS
     * @param  list<PathRule>  $redirects  `_redirects` then netlify.toml
     * @param  list<HeaderRule>  $headers  `_headers` then netlify.toml
     * @param  list<string>  $packages  package.json dependencies
     */
    public function build(array $site, array $env, array $shared, array $forms, ?string $database, bool $owner, array $records, ?NetlifyConfig $config, array $redirects, array $headers, array $packages): SourceProject
    {
        $id = SourceValues::string($site, 'id') ?? '';
        $name = SourceValues::string($site, 'name') ?? $id;
        $settings = SourceValues::object($site, 'build_settings');
        $read = new NetlifyVariables($this->values)->read($env);
        $variables = $this->withConfig($read['production'], $read['preview'], $config);
        $own = array_map(static fn (SourceVariable $variable): string => $variable->key, $variables);
        $shared = array_values(array_filter($shared, static fn (SourceVariable $variable): bool => ! in_array($variable->key, $own, true)));

        $found = HostedDatabases::detect(array_values(array_filter([...$variables, ...$shared], static fn (SourceVariable $variable): bool => ! $variable->preview)), [], $this->values);
        $databases = $found['databases'];
        $notes = $found['notes'];

        if ($database !== null) {
            [$netlify, $added] = $this->netlifyDatabase($id, $database, $owner, $databases, $own);
            $databases = $netlify instanceof SourceDatabase ? [...$databases, $netlify] : $databases;
            $variables = [...$variables, ...$added];
        }

        [$kind, $classified, $schedules] = $this->kind($site, $config, $packages);
        $notes = [...$classified, ...$notes, ...$this->notes($site, $read, $forms, $config, $packages)];

        $output = $config?->publishDirectory() ?? SourceValues::string($settings, 'dir');

        if ($kind === SourceServiceKind::StaticSite && $output !== null && ! in_array(trim($output, '/'), self::COMMON_OUTPUT, true)) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, "Netlify publishes the files in {$output}. launchroom’s static build finds the usual output folders; check the first deploy serves the right one.");
        }

        $hostnames = self::hostnames($site);
        $routes = HostedRouting::translate($redirects, $headers, $hostnames, 'Netlify');
        $git = self::git($settings);

        $services = [new SourceService(
            ref: $id,
            name: $name,
            kind: $kind ?? SourceServiceKind::StaticSite,
            git: $git,
            build: new SourceBuild(
                builder: $kind === SourceServiceKind::App ? SourceBuilder::Auto : SourceBuilder::StaticFiles,
                buildCommand: $config?->buildCommand() ?? SourceValues::string($settings, 'cmd'),
            ),
            domains: $this->domains($site, $records, $routes->redirects, $routes->headers),
            variables: $variables,
            unsupported: [...$notes, ...$routes->unsupported],
        )];

        foreach ($schedules as $function => $cron) {
            $services[] = new SourceService(
                ref: $id.':schedule:'.$function,
                name: $function,
                kind: SourceServiceKind::Cron,
                git: $git,
                schedule: $cron,
                unsupported: [new SourceUnsupported(UnsupportedFeature::Serverless, "{$function} is a Netlify scheduled function, which runs only on Netlify. Move the job into a route of an app and add a cron that requests the path.")],
            );
        }

        return new SourceProject($id, $name, [new SourceEnvironment('production', 'Production', true, $services, $databases, $shared)]);
    }

    /**
     * What a site's config files add to its service read without them (the
     * repository was picked after discovery, docs/25 §2.3): the build
     * command, netlify.toml's values, build plugins, the response headers and
     * host redirects of its domains, Edge Functions on a static site and
     * scheduled functions (as cron services that say they can't come along).
     * The same rules as build(); the site's own settings win.
     *
     * @param  list<PathRule>  $redirects  `_redirects` then netlify.toml
     * @param  list<HeaderRule>  $headers  `_headers` then netlify.toml
     */
    public function applyConfig(SourceEnvironment $environment, SourceService $service, ?NetlifyConfig $config, array $redirects, array $headers): void
    {
        $notes = $service->unsupported;

        if ($config instanceof NetlifyConfig) {
            $build = $service->build ?? new SourceBuild;
            $service->build = new SourceBuild($build->builder, $build->dockerfile, $build->target, $build->installCommand, $config->buildCommand() ?? $build->buildCommand);
            $service->variables = $this->withConfig(
                array_values(array_filter($service->variables, static fn (SourceVariable $variable): bool => ! $variable->preview)),
                array_values(array_filter($service->variables, static fn (SourceVariable $variable): bool => $variable->preview)),
                $config,
            );

            if ($config->plugins !== []) {
                $notes[] = new SourceUnsupported(UnsupportedFeature::Other, 'Netlify build plugins ('.$this->examples($config->plugins).') don’t run here.');
            }

            $output = $config->publishDirectory();

            if ($service->kind === SourceServiceKind::StaticSite && $output !== null && ! in_array(trim($output, '/'), self::COMMON_OUTPUT, true)) {
                $notes[] = new SourceUnsupported(UnsupportedFeature::Other, "Netlify publishes the files in {$output}. launchroom’s static build finds the usual output folders; check the first deploy serves the right one.");
            }

            if ($service->kind === SourceServiceKind::StaticSite && $config->edgeFunctions !== []) {
                $notes[] = new SourceUnsupported(UnsupportedFeature::EdgeFunction, 'It runs Netlify Edge Functions on its pages, which run only on Netlify. Move that logic into the pages or a server to import it.');
            }

            foreach ($config->schedules as $function => $cron) {
                $ref = $service->ref.':schedule:'.$function;

                if (! array_any($environment->services, static fn (SourceService $other): bool => $other->ref === $ref)) {
                    $environment->services[] = new SourceService(
                        ref: $ref,
                        name: $function,
                        kind: SourceServiceKind::Cron,
                        git: $service->git,
                        schedule: $cron,
                        unsupported: [new SourceUnsupported(UnsupportedFeature::Serverless, "{$function} is a Netlify scheduled function, which runs only on Netlify. Move the job into a route of an app and add a cron that requests the path.")],
                    );
                }
            }
        }

        $hostnames = array_values(array_map(static fn (SourceDomain $domain): string => $domain->hostname, array_filter($service->domains, static fn (SourceDomain $domain): bool => ! $domain->generated)));
        $routes = HostedRouting::translate($redirects, $headers, $hostnames, 'Netlify');

        foreach ($service->domains as $domain) {
            if ($domain->generated) {
                continue;
            }

            $domain->redirectTo ??= $routes->redirects[$domain->hostname] ?? null;

            if ($domain->headers === []) {
                $domain->headers = $routes->headers;
            }
        }

        // A second pick of the same repository reads the files again: each note once.
        $kept = [];

        foreach ([...$notes, ...$routes->unsupported] as $note) {
            $kept[$note->kind->value.'|'.$note->detail] ??= $note;
        }

        $service->unsupported = array_values($kept);
    }

    /**
     * What the site builds, with the notes that decide it and its scheduled
     * functions (function => cron).
     *
     * @param  array<array-key, mixed>  $site
     * @param  list<string>  $packages
     * @return array{SourceServiceKind|null, list<SourceUnsupported>, array<string, string>}
     */
    private function kind(array $site, ?NetlifyConfig $config, array $packages): array
    {
        $deploy = SourceValues::object($site, 'published_deploy');
        $framework = SourceValues::string($deploy, 'framework');
        $schedules = $config->schedules ?? [];

        foreach (SourceValues::rows($deploy, 'function_schedules') as $schedule) {
            if (($name = SourceValues::string($schedule, 'name')) !== null && ($cron = SourceValues::string($schedule, 'cron')) !== null) {
                $schedules[$name] = $cron;
            }
        }

        $names = [];

        foreach (SourceValues::rows($deploy, 'available_functions') as $function) {
            if (($name = SourceValues::string($function, 'n') ?? SourceValues::string($function, 'name')) !== null) {
                $names[] = $name;
            }
        }

        $generated = array_values(array_filter($names, self::generated(...)));
        $user = array_values(array_filter($names, static fn (string $name): bool => ! self::generated($name) && ! isset($schedules[$name]) && ! str_starts_with($name, 'identity-')));
        $edge = SourceValues::bool($deploy, 'edge_functions_present') || ($config->edgeFunctions ?? []) !== [];
        $server = in_array($framework, self::SERVER, true) || (in_array($framework, self::EITHER, true) && $generated !== []);
        $notes = [];

        if ($server) {
            $adapter = self::ADAPTERS[(string) $framework] ?? null;

            if ($adapter !== null) {
                $notes[] = new SourceUnsupported(UnsupportedFeature::Other, $adapter);
            }

            if ($user !== []) {
                $notes[] = new SourceUnsupported(UnsupportedFeature::PlatformFeature, 'Its Netlify Functions ('.$this->examples($user).') don’t come along. Move them into routes of the app.');
            }

            if ($edge && $framework !== 'next') {
                $notes[] = new SourceUnsupported(UnsupportedFeature::PlatformFeature, 'Its Edge Functions run only on Netlify and don’t come along.');
            }

            return [SourceServiceKind::App, $notes, $schedules];
        }

        if ($user !== []) {
            return [null, [new SourceUnsupported(UnsupportedFeature::Serverless, 'Its pages call Netlify Functions ('.$this->examples($user).'), which run only on Netlify. Put them behind a server to import it.')], $schedules];
        }

        if ($edge) {
            return [null, [new SourceUnsupported(UnsupportedFeature::EdgeFunction, 'It runs Netlify Edge Functions on its pages, which run only on Netlify. Move that logic into the pages or a server to import it.')], $schedules];
        }

        if ($names === [] && SourceValues::object($site, 'published_deploy') === [] && in_array('@netlify/functions', $packages, true)) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, 'Netlify has no published deploy to check, so it comes over as a static site. Netlify Functions it may have don’t come along.');
        }

        return [SourceServiceKind::StaticSite, $notes, $schedules];
    }

    /**
     * Forms, Identity, Blobs, build plugins and values for branches.
     *
     * @param  array<array-key, mixed>  $site
     * @param  array{production: list<SourceVariable>, preview: list<SourceVariable>, branch: list<string>, development: list<string>}  $read
     * @param  list<array<array-key, mixed>>  $forms
     * @param  list<string>  $packages
     * @return list<SourceUnsupported>
     */
    private function notes(array $site, array $read, array $forms, ?NetlifyConfig $config, array $packages): array
    {
        $notes = [];
        $names = array_values(array_filter(array_map(static fn (array $form): ?string => SourceValues::string($form, 'name'), $forms), is_string(...)));

        if ($names !== []) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Forms, 'Its forms ('.$this->examples($names).') stop collecting submissions here: launchroom has no forms. The submissions so far stay on Netlify.');
        }

        $functions = array_map(static fn (array $function): string => SourceValues::string($function, 'n') ?? '', SourceValues::rows(SourceValues::object($site, 'published_deploy'), 'available_functions'));

        if (array_any($functions, static fn (string $name): bool => str_starts_with($name, 'identity-')) || in_array('netlify-identity-widget', $packages, true) || in_array('gotrue-js', $packages, true)) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::PlatformFeature, 'It signs people in with Netlify Identity, which stays on Netlify. Accounts can’t be exported with their passwords.');
        }

        if (in_array('@netlify/blobs', $packages, true)) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::PlatformFeature, 'It stores data in Netlify Blobs, which stay on Netlify and are only reachable from there.');
        }

        if (($config->plugins ?? []) !== []) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, 'Netlify build plugins ('.$this->examples($config->plugins ?? []).') don’t run here.');
        }

        if ($read['branch'] !== []) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, 'Values for branch deploys ('.$this->examples(array_values(array_unique($read['branch']))).') aren’t imported: previews here share one set of preview values.');
        }

        if ($read['development'] !== []) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, 'Values only for local development ('.$this->examples($read['development']).') stay on Netlify: launchroom has no development environment.');
        }

        return $notes;
    }

    /**
     * Netlify Database as a managed Postgres, and the variables Netlify sets
     * for it by itself (the app reads them; the planner points them at the
     * imported database). With only the read-only connection the copy asks
     * for the owner's.
     *
     * @param  list<SourceDatabase>  $databases  already found through variables
     * @param  list<string>  $own  keys the site sets itself
     * @return array{SourceDatabase|null, list<SourceVariable>}
     */
    private function netlifyDatabase(string $siteId, string $url, bool $owner, array $databases, array $own): array
    {
        $ref = $this->values->seal($url);
        $variables = array_map(static fn (string $key): SourceVariable => new SourceVariable($key, $ref, secret: true), array_values(array_diff(self::DATABASE_KEYS, $own)));
        $found = HostedDatabases::detect([new SourceVariable(self::DATABASE_KEYS[0], $ref)], [], $this->values)['databases'][0] ?? null;

        if (! $found instanceof SourceDatabase || array_any($databases, static fn (SourceDatabase $database): bool => array_intersect($database->hostnames, $found->hostnames) !== [])) {
            return [null, $variables];
        }

        $found->ref = 'netlify-database:'.$siteId;
        $found->name = 'netlify-database';

        if (! $owner) {
            $found->users = [];
            $found->access = new DataAccess(unlock: DataUnlock::NetlifyDatabaseOwner);
        }

        return [$found, $variables];
    }

    /**
     * Values set in netlify.toml that the site doesn't set in Netlify's UI:
     * `[build.environment]` and `[context.production.environment]` for
     * production, `[context.deploy-preview.environment]` for previews.
     *
     * @param  list<SourceVariable>  $production
     * @param  list<SourceVariable>  $preview
     * @return list<SourceVariable>
     */
    private function withConfig(array $production, array $preview, ?NetlifyConfig $config): array
    {
        $keys = array_map(static fn (SourceVariable $variable): string => $variable->key, $production);
        $previewKeys = array_map(static fn (SourceVariable $variable): string => $variable->key, $preview);

        foreach ([...$config->environment['build'] ?? [], ...$config->environment['production'] ?? []] as $key => $value) {
            if (! in_array((string) $key, $keys, true)) {
                $production[] = new SourceVariable((string) $key, $this->values->seal($value));
                $keys[] = (string) $key;
            }
        }

        foreach ($config->environment['deploy-preview'] ?? [] as $key => $value) {
            if (! in_array((string) $key, $previewKeys, true)) {
                $preview[] = new SourceVariable((string) $key, $this->values->seal($value), preview: true);
            }
        }

        return [...$production, ...$preview];
    }

    /**
     * @param  array<array-key, mixed>  $site
     * @param  array<string, list<string>>  $records
     * @param  array<string, string>  $redirects
     * @param  array<string, string>  $headers
     * @return list<SourceDomain>
     */
    private function domains(array $site, array $records, array $redirects, array $headers): array
    {
        $custom = strtolower(SourceValues::string($site, 'custom_domain') ?? '');
        $domains = [];

        foreach (self::hostnames($site) as $hostname) {
            // Netlify sends www.<custom domain> to the custom domain by itself.
            $redirect = $redirects[$hostname] ?? ($custom !== '' && $hostname === 'www.'.$custom ? $custom : null);
            $domains[] = new SourceDomain(
                hostname: $hostname,
                redirectTo: $redirect,
                dnsAtSource: isset($records[$hostname]),
                headers: $headers,
                sourceRecords: $records[$hostname] ?? [],
            );
        }

        $default = SourceValues::host(SourceValues::string($site, 'ssl_url') ?? SourceValues::string($site, 'url'));

        if ($default !== null && str_ends_with($default, self::GENERATED_SUFFIX)) {
            $domains[] = new SourceDomain(hostname: $default, generated: true);
        }

        return $domains;
    }

    /** Functions Netlify's framework adapters generate (the framework's server, image CDN). */
    private static function generated(string $name): bool
    {
        return str_starts_with($name, '___netlify') || in_array($name, ['_ipx', 'ssr', 'server', 'render', 'sveltekit-render', 'remix-server', '__api', '__ssr', '__dsg', 'angular-ssr'], true);
    }

    /**
     * @param  list<string>  $items
     */
    private function examples(array $items): string
    {
        return implode(', ', array_slice($items, 0, 3)).(count($items) > 3 ? ' and '.(count($items) - 3).' more' : '');
    }
}
