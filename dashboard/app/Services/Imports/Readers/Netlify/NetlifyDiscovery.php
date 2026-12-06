<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Netlify;

use App\Contracts\Imports\DiscoveryProgress;
use App\Contracts\Imports\RepositoryFiles;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\SourceValues;
use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\HeaderRule;
use App\Support\Imports\ConfigFiles\NetlifyConfig;
use App\Support\Imports\ConfigFiles\NetlifyHeaders;
use App\Support\Imports\ConfigFiles\NetlifyRedirects;
use App\Support\Imports\ConfigFiles\NetlifyToml;
use App\Support\Imports\ConfigFiles\PathRule;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;

/**
 * Netlify discovery as resumable steps (docs/25 §2.3): the teams, every
 * team's sites (paged), shared variables and DNS zones, then one site at a
 * time with its settings, variables, forms, Netlify Database, the DNS
 * records of zones Netlify hosts and, from the repository, `netlify.toml`,
 * `_redirects`, `_headers` and `package.json`. A finished site lands in
 * `$state` as its inventory (refs only), so a rate limit loses at most the
 * site being read.
 *
 * State (JSON, refs only):
 * - `accounts`: [{id, slug, name}]
 * - `listing`: account id => {ids: [site id], page: int, done: bool}
 * - `shared`: account id => [SourceVariable as array] (values sealed)
 * - `zones`: account id => {zone name: zone id}
 * - `records`: zone id => [{hostname, line}]
 * - `sites`: site id => SourceProject as array
 * - `requests`, `warnings`
 */
final class NetlifyDiscovery
{
    /** More sites than this in one team are cut with a warning. */
    public const int MAX_SITES = 500;

    /** Where a `_redirects` or `_headers` file may sit besides the publish folder. */
    private const array STATIC_FOLDERS = ['public', 'static'];

    /**
     * @param  array<string, mixed>  $state
     */
    public function __construct(
        private readonly NetlifyApi $api,
        private readonly SourceConnection $connection,
        private readonly SealedValues $values,
        private readonly DiscoveryProgress $progress,
        public array $state = [],
    ) {}

    /**
     * @throws SourceReaderFailed
     */
    public function run(): void
    {
        foreach ($this->accounts() as $account) {
            $this->listing($account);
            $this->shared($account['id']);
            $this->zones($account);
        }

        foreach ($this->accounts() as $account) {
            foreach ($this->ids($account['id']) as $id) {
                if (! array_key_exists($id, $this->bucket('sites'))) {
                    $this->put('sites', $id, $this->site($account, $id)?->toArray());
                    $this->report(DiscoveryPhase::Services);
                }
            }
        }
    }

    /**
     * The teams the token reaches (the connection's scope limits it to one, by id or slug).
     *
     * @return list<array{id: string, slug: string, name: string}>
     *
     * @throws SourceReaderFailed
     */
    public function accounts(): array
    {
        if (! is_array($this->state['accounts'] ?? null)) {
            $accounts = [];

            foreach (array_filter($this->get('/accounts') ?? [], is_array(...)) as $account) {
                $id = SourceValues::string($account, 'id');

                if ($id !== null) {
                    $accounts[] = ['id' => $id, 'slug' => SourceValues::string($account, 'slug') ?? $id, 'name' => SourceValues::string($account, 'name') ?? SourceValues::string($account, 'slug') ?? $id];
                }
            }

            $this->state['accounts'] = $accounts;
            $this->report(DiscoveryPhase::Projects);
        }

        $accounts = [];

        foreach (is_array($this->state['accounts']) ? $this->state['accounts'] : [] as $account) {
            if (is_array($account) && is_string($account['id'] ?? null) && is_string($account['slug'] ?? null) && is_string($account['name'] ?? null)
                && ($this->connection->scope === null || in_array($this->connection->scope, [$account['id'], $account['slug']], true))) {
                $accounts[] = ['id' => $account['id'], 'slug' => $account['slug'], 'name' => $account['name']];
            }
        }

        return $accounts;
    }

    /**
     * @return list<SourceProject>
     */
    public function projects(): array
    {
        $projects = [];

        foreach ($this->accounts() as $account) {
            foreach ($this->ids($account['id']) as $id) {
                $site = $this->entry('sites', $id);

                if (is_array($site)) {
                    $projects[] = SourceProject::from($site);
                }
            }
        }

        return $projects;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return array_values(array_filter($this->bucket('warnings'), is_string(...)));
    }

    public function done(): int
    {
        return is_int($this->state['requests'] ?? null) ? $this->state['requests'] : 0;
    }

    public function total(): ?int
    {
        $count = 0;

        foreach ($this->bucket('listing') as $listing) {
            if (! is_array($listing) || ($listing['done'] ?? false) !== true) {
                return null;
            }

            $count += is_array($listing['ids'] ?? null) ? count($listing['ids']) : 0;
        }

        // About four requests per site, plus the lists.
        return max($this->done(), $count * 4 + 1 + 3 * count($this->accounts()));
    }

    /**
     * @param  array{id: string, slug: string, name: string}  $account
     *
     * @throws SourceReaderFailed
     */
    private function listing(array $account): void
    {
        $listing = $this->arrayOr($this->entry('listing', $account['id'])) ?? ['ids' => [], 'page' => 1, 'done' => false];

        while (($listing['done'] ?? false) !== true) {
            $page = is_int($listing['page'] ?? null) ? $listing['page'] : 1;
            $sites = array_values(array_filter($this->get('/'.rawurlencode($account['slug']).'/sites', ['page' => $page, 'per_page' => NetlifyApi::PAGE]) ?? [], is_array(...)));
            $ids = is_array($listing['ids'] ?? null) ? array_values(array_filter($listing['ids'], is_string(...))) : [];

            foreach ($sites as $site) {
                if (($id = SourceValues::string($site, 'id')) !== null && ! in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }

            $full = count($ids) >= self::MAX_SITES;
            $more = count($sites) === NetlifyApi::PAGE;

            if ($full && $more) {
                $this->warn('A Netlify team has more than '.self::MAX_SITES.' sites; launchroom read the first '.self::MAX_SITES.'.');
            }

            $listing = ['ids' => array_slice($ids, 0, self::MAX_SITES), 'page' => $page + 1, 'done' => ! $more || $full];
            $this->put('listing', $account['id'], $listing);
            $this->report(DiscoveryPhase::Projects);
        }
    }

    /**
     * The team's shared variables (every site reads them unless it sets the key itself).
     *
     * @throws SourceReaderFailed
     */
    private function shared(string $accountId): void
    {
        if (is_array($this->entry('shared', $accountId))) {
            return;
        }

        $rows = array_values(array_filter($this->get('/accounts/'.rawurlencode($accountId).'/env') ?? [], is_array(...)));
        $variables = new NetlifyVariables($this->values)->read($rows);
        $this->put('shared', $accountId, array_map(static fn (SourceVariable $variable): array => $variable->toArray(), $variables['production']));
        $this->report(DiscoveryPhase::Variables);
    }

    /**
     * The team's DNS zones on Netlify DNS.
     *
     * @param  array{id: string, slug: string, name: string}  $account
     *
     * @throws SourceReaderFailed
     */
    private function zones(array $account): void
    {
        if (is_array($this->entry('zones', $account['id']))) {
            return;
        }

        $zones = [];

        foreach (array_filter($this->get('/dns_zones', ['account_slug' => $account['slug']]) ?? [], is_array(...)) as $zone) {
            $name = SourceValues::string($zone, 'name');
            $id = SourceValues::string($zone, 'id');

            if ($name !== null && $id !== null) {
                $zones[strtolower($name)] = $id;
            }
        }

        $this->put('zones', $account['id'], $zones);
        $this->report(DiscoveryPhase::Domains);
    }

    /**
     * @return list<string>
     */
    private function ids(string $accountId): array
    {
        $ids = $this->arrayOr($this->arrayOr($this->entry('listing', $accountId))['ids'] ?? null) ?? [];

        return array_values(array_filter($ids, is_string(...)));
    }

    /**
     * One site read whole.
     *
     * @param  array{id: string, slug: string, name: string}  $account
     *
     * @throws SourceReaderFailed
     */
    private function site(array $account, string $id): ?SourceProject
    {
        $site = $this->get('/sites/'.rawurlencode($id));

        if ($site === null) {
            return null;
        }

        $env = array_values(array_filter($this->get('/accounts/'.rawurlencode($account['id']).'/env', ['site_id' => $id]) ?? [], is_array(...)));
        $this->report(DiscoveryPhase::Variables);
        $forms = array_values(array_filter($this->get('/sites/'.rawurlencode($id).'/forms') ?? [], is_array(...)));
        [$database, $owner] = $this->database($id);
        $this->report(DiscoveryPhase::Databases);

        $git = NetlifySite::git(SourceValues::object($site, 'build_settings'));
        $files = $this->files($site, $git);
        $records = [];

        foreach (NetlifySite::hostnames($site) as $hostname) {
            $zone = $this->zoneOf($account['id'], $hostname);

            if ($zone !== null) {
                $records[$hostname] = $this->records($zone[1], $zone[0], $hostname);
            }
        }

        $shared = array_values(array_map(static fn (mixed $row): SourceVariable => SourceVariable::from(is_array($row) ? $row : []), $this->arrayOr($this->entry('shared', $account['id'])) ?? []));

        return new NetlifySite($this->values)->build($site, $env, $shared, $forms, $database, $owner, $records, ...$files);
    }

    /**
     * The site's Netlify Database connection string, with the owner role
     * when the token may read it, else the read-only one.
     *
     * @return array{?string, bool} [connection string, is the owner's]
     *
     * @throws SourceReaderFailed
     */
    private function database(string $siteId): array
    {
        foreach (['netlifydb_owner', 'netlifydb_readonly'] as $role) {
            try {
                $answer = $this->get('/sites/'.rawurlencode($siteId).'/database', ['role' => $role]);
            } catch (SourceReaderFailed $e) {
                if ($e->reason === SourceFailureReason::MissingScope) {
                    continue;
                }

                throw $e;
            }

            if ($answer === null) {
                return [null, false];
            }

            $url = SourceValues::string($answer, 'connection_string');

            return [$url, $url !== null && $role === 'netlifydb_owner'];
        }

        return [null, false];
    }

    /**
     * The site's config files from its repository, when the team's git
     * connections reach it: `netlify.toml` in the base directory, then
     * `_redirects` and `_headers` in the publish folder (or `public/`,
     * `static/`, which most builds copy), and `package.json`.
     *
     * @param  array<array-key, mixed>  $site
     * @return array{config: ?NetlifyConfig, redirects: list<PathRule>, headers: list<HeaderRule>, packages: list<string>}
     */
    private function files(array $site, ?SourceGit $git): array
    {
        $empty = ['config' => null, 'redirects' => [], 'headers' => [], 'packages' => []];
        $files = $this->connection->files;

        if (! $git instanceof SourceGit || ! $files instanceof RepositoryFiles) {
            return $empty;
        }

        $name = SourceValues::string($site, 'name') ?? 'A site';
        $base = trim($git->rootDirectory, '/');
        $path = static fn (string $file): string => ltrim($base.'/'.ltrim($file, '/'), '/');
        $config = null;

        try {
            $toml = $files->read($git, $path(NetlifyToml::FILE));
            $config = $toml === null ? null : NetlifyToml::parse($toml);
        } catch (ConfigFileInvalid $e) {
            $this->warn("{$name}: {$e->getMessage()}");
        }

        $publish = trim($config?->publishDirectory() ?? SourceValues::string(SourceValues::object($site, 'build_settings'), 'dir') ?? '', '/');
        $folders = array_values(array_unique(array_filter([$publish, ...self::STATIC_FOLDERS], static fn (string $folder): bool => $folder !== '' && ! str_contains($folder, '..'))));
        $redirects = [];
        $headers = [];

        foreach ($folders as $folder) {
            try {
                $content = $redirects === [] ? $files->read($git, $path($folder.'/'.NetlifyRedirects::FILE)) : null;
                $redirects = $content === null ? $redirects : NetlifyRedirects::parse($content);
                $content = $headers === [] ? $files->read($git, $path($folder.'/'.NetlifyHeaders::FILE)) : null;
                $headers = $content === null ? $headers : NetlifyHeaders::parse($content);
            } catch (ConfigFileInvalid $e) {
                $this->warn("{$name}: {$e->getMessage()}");
            }
        }

        $packages = [];
        $package = $files->read($git, $path('package.json'));
        $decoded = $package === null ? null : json_decode($package, true);

        if (is_array($decoded)) {
            foreach (['dependencies', 'devDependencies'] as $section) {
                $packages = [...$packages, ...array_keys(SourceValues::object($decoded, $section))];
            }
        }

        // Netlify applies _redirects before the netlify.toml rules.
        return [
            'config' => $config,
            'redirects' => [...$redirects, ...$config->redirects ?? []],
            'headers' => [...$headers, ...$config->headers ?? []],
            'packages' => array_values(array_filter($packages, is_string(...))),
        ];
    }

    /**
     * The Netlify DNS zone a hostname belongs to: [zone name, zone id].
     *
     * @return array{string, string}|null
     */
    private function zoneOf(string $accountId, string $hostname): ?array
    {
        $zones = $this->arrayOr($this->entry('zones', $accountId)) ?? [];
        $best = null;

        foreach ($zones as $zone => $id) {
            $zone = (string) $zone;

            if (is_string($id) && ($hostname === $zone || str_ends_with($hostname, '.'.$zone)) && ($best === null || strlen($zone) > strlen($best[0]))) {
                $best = [$zone, $id];
            }
        }

        return $best;
    }

    /**
     * The zone's records for one hostname, as "TYPE name value" lines.
     *
     * @return list<string>
     *
     * @throws SourceReaderFailed
     */
    private function records(string $zoneId, string $zone, string $hostname): array
    {
        if (! is_array($this->entry('records', $zoneId))) {
            $rows = [];

            foreach (array_filter($this->get('/dns_zones/'.rawurlencode($zoneId).'/dns_records') ?? [], is_array(...)) as $record) {
                $host = strtolower(SourceValues::string($record, 'hostname') ?? '');
                $type = SourceValues::string($record, 'type');
                $value = SourceValues::string($record, 'value');

                if ($host !== '' && $type !== null && $value !== null) {
                    $rows[] = ['hostname' => $host, 'line' => $type.' '.($host === $zone ? '@' : substr($host, 0, -strlen($zone) - 1)).' '.$value];
                }
            }

            $this->put('records', $zoneId, $rows);
        }

        $lines = [];

        foreach ($this->arrayOr($this->entry('records', $zoneId)) ?? [] as $row) {
            if (is_array($row) && ($row['hostname'] ?? null) === $hostname && is_string($row['line'] ?? null)) {
                $lines[] = $row['line'];
            }
        }

        return $lines;
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<array-key, mixed>|null
     *
     * @throws SourceReaderFailed
     */
    private function get(string $path, array $query = []): ?array
    {
        $this->state['requests'] = $this->done() + 1;

        return $this->api->get($this->connection, $path, $query);
    }

    private function warn(string $warning): void
    {
        $warnings = $this->warnings();

        if (! in_array($warning, $warnings, true)) {
            $this->state['warnings'] = [...$warnings, $warning];
        }
    }

    /**
     * One part of the state as an array ([] when missing).
     *
     * @return array<array-key, mixed>
     */
    private function bucket(string $name): array
    {
        $bucket = $this->state[$name] ?? [];

        return is_array($bucket) ? $bucket : [];
    }

    private function entry(string $name, string $key): mixed
    {
        return $this->bucket($name)[$key] ?? null;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function arrayOr(mixed $value): ?array
    {
        return is_array($value) ? $value : null;
    }

    private function put(string $name, string $key, mixed $value): void
    {
        $bucket = $this->bucket($name);
        $bucket[$key] = $value;
        $this->state[$name] = $bucket;
    }

    private function report(DiscoveryPhase $phase): void
    {
        $this->progress->report($phase, $this->done(), $this->total());
    }
}
