<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Vercel;

use App\Contracts\Imports\DiscoveryProgress;
use App\Contracts\Imports\RepositoryFiles;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceProject;
use App\Enums\Imports\DiscoveryPhase;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\SourceValues;
use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\VercelConfig;
use App\Support\Imports\ConfigFiles\VercelJson;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;

/**
 * Vercel discovery as resumable steps (docs/25 §2.3): the teams, every
 * team's projects (paged) and domains, then one project at a time with its
 * settings, variables, domains, production deployment (only to tell a
 * server from functions), the DNS records of zones Vercel hosts and its
 * `vercel.json` from the repository. A finished project lands in `$state`
 * as its inventory (refs only), so a rate limit loses at most the project
 * being read: the run pauses with `$state` as its checkpoint.
 *
 * State (JSON, refs only):
 * - `teams`: [{id, slug, name}]
 * - `listing`: teamId => {ids: [project id], next: ?int, done: bool}
 * - `zones`: teamId => {apex domain: true} for domains on Vercel's nameservers
 * - `records`: "teamId|apex" => [record lines]
 * - `projects`: project id => SourceProject as array
 * - `requests`, `warnings`
 */
final class VercelDiscovery
{
    /** More projects than this in one team are cut with a warning. */
    public const int MAX_PROJECTS = 500;

    /**
     * @param  array<string, mixed>  $state
     */
    public function __construct(
        private readonly VercelApi $api,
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
        foreach ($this->teams() as $team) {
            $this->listing($team['id']);
            $this->zones($team['id']);
        }

        foreach ($this->teams() as $team) {
            foreach ($this->ids($team['id']) as $id) {
                if (! array_key_exists($id, $this->bucket('projects'))) {
                    $this->put('projects', $id, $this->project($team, $id)?->toArray());
                    $this->report(DiscoveryPhase::Services);
                }
            }
        }
    }

    /**
     * The teams the token reaches (the connection's scope limits it to one).
     *
     * @return list<array{id: string, slug: string, name: string}>
     *
     * @throws SourceReaderFailed
     */
    public function teams(): array
    {
        if (! is_array($this->state['teams'] ?? null)) {
            $teams = [];

            foreach (SourceValues::rows($this->get('/v2/teams', null, ['limit' => VercelApi::PAGE]) ?? [], 'teams') as $team) {
                $id = SourceValues::string($team, 'id');

                if ($id !== null) {
                    $teams[] = ['id' => $id, 'slug' => SourceValues::string($team, 'slug') ?? $id, 'name' => SourceValues::string($team, 'name') ?? SourceValues::string($team, 'slug') ?? $id];
                }
            }

            $this->state['teams'] = $teams;
            $this->report(DiscoveryPhase::Projects);
        }

        $teams = [];

        foreach (is_array($this->state['teams']) ? $this->state['teams'] : [] as $team) {
            if (is_array($team) && is_string($team['id'] ?? null) && ($this->connection->scope === null || in_array($this->connection->scope, [$team['id'], $team['slug'] ?? null], true))) {
                $teams[] = ['id' => $team['id'], 'slug' => is_string($team['slug'] ?? null) ? $team['slug'] : $team['id'], 'name' => is_string($team['name'] ?? null) ? $team['name'] : $team['id']];
            }
        }

        return $teams;
    }

    /**
     * Finished projects in the order they were listed.
     *
     * @return list<SourceProject>
     */
    public function projects(): array
    {
        $projects = [];

        foreach ($this->teams() as $team) {
            foreach ($this->ids($team['id']) as $id) {
                $project = $this->entry('projects', $id);

                if (is_array($project)) {
                    $projects[] = SourceProject::from($project);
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

        // About four requests per project, plus the lists.
        return max($this->done(), $count * 4 + 1 + 2 * count($this->teams()));
    }

    /**
     * @throws SourceReaderFailed
     */
    private function listing(string $teamId): void
    {
        $listing = $this->arrayOr($this->entry('listing', $teamId)) ?? ['ids' => [], 'next' => null, 'done' => false];

        while (($listing['done'] ?? false) !== true) {
            $query = ['limit' => VercelApi::PAGE, ...(is_int($listing['next'] ?? null) ? ['until' => $listing['next']] : [])];
            $page = $this->get('/v10/projects', $teamId, $query) ?? [];
            $ids = is_array($listing['ids'] ?? null) ? array_values(array_filter($listing['ids'], is_string(...))) : [];

            foreach (SourceValues::rows($page, 'projects') as $project) {
                if (($id = SourceValues::string($project, 'id')) !== null && ! in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }

            $next = SourceValues::object($page, 'pagination')['next'] ?? null;
            $full = count($ids) >= self::MAX_PROJECTS;
            $listing = ['ids' => array_slice($ids, 0, self::MAX_PROJECTS), 'next' => is_int($next) ? $next : null, 'done' => ! is_int($next) || $full];

            if ($full && is_int($next)) {
                $this->warn('A Vercel team has more than '.self::MAX_PROJECTS.' projects; launchroom read the first '.self::MAX_PROJECTS.'.');
            }

            $this->put('listing', $teamId, $listing);
            $this->report(DiscoveryPhase::Projects);
        }
    }

    /**
     * The team's domains whose zone Vercel hosts (its nameservers).
     *
     * @throws SourceReaderFailed
     */
    private function zones(string $teamId): void
    {
        if ($this->entry('zones', $teamId) !== null) {
            return;
        }

        $zones = [];

        foreach (SourceValues::rows($this->get('/v5/domains', $teamId, ['limit' => VercelApi::PAGE]) ?? [], 'domains') as $domain) {
            $name = SourceValues::string($domain, 'name');

            if ($name !== null && SourceValues::string($domain, 'serviceType') === 'zeit.world') {
                $zones[strtolower($name)] = true;
            }
        }

        $this->put('zones', $teamId, $zones);
        $this->report(DiscoveryPhase::Domains);
    }

    /**
     * @return list<string>
     */
    private function ids(string $teamId): array
    {
        $ids = $this->arrayOr($this->arrayOr($this->entry('listing', $teamId))['ids'] ?? null) ?? [];

        return array_values(array_filter($ids, is_string(...)));
    }

    /**
     * One project read whole.
     *
     * @param  array{id: string, slug: string, name: string}  $team
     *
     * @throws SourceReaderFailed
     */
    private function project(array $team, string $id): ?SourceProject
    {
        $project = $this->get('/v9/projects/'.rawurlencode($id), $team['id']);

        if ($project === null) {
            return null;
        }

        $env = $this->get('/v10/projects/'.rawurlencode($id).'/env', $team['id'], ['decrypt' => 'true']) ?? [];
        $this->report(DiscoveryPhase::Variables);
        $domains = SourceValues::rows($this->get('/v9/projects/'.rawurlencode($id).'/domains', $team['id'], ['limit' => VercelApi::PAGE]) ?? [], 'domains');
        $this->report(DiscoveryPhase::Domains);

        $config = $this->config($project);
        $deployment = null;
        $production = SourceValues::object(SourceValues::object($project, 'targets'), 'production');
        $deploymentId = SourceValues::string($production, 'id');

        // Only a project without a server preset needs its deployment: functions there mean it has no server.
        if (VercelFrameworks::server(SourceValues::string($project, 'framework') ?? $config?->framework) !== true && $deploymentId !== null) {
            $deployment = $this->get('/v13/deployments/'.rawurlencode($deploymentId), $team['id']);
        }

        $records = [];

        foreach ($domains as $domain) {
            $apex = strtolower(SourceValues::string($domain, 'apexName') ?? '');

            if ($apex !== '' && isset($this->arrayOr($this->entry('zones', $team['id']))[$apex])) {
                $records[$apex] = $this->records($team['id'], $apex);
            }
        }

        return new VercelProject($this->values)->build($project, SourceValues::rows($env, 'envs'), $domains, $deployment, $records, $config);
    }

    /**
     * The project's vercel.json from its repository, when the team's git
     * connections reach it.
     *
     * @param  array<array-key, mixed>  $project
     */
    private function config(array $project): ?VercelConfig
    {
        $link = SourceValues::object($project, 'link');
        $git = VercelProject::git($link, SourceValues::string($project, 'rootDirectory'));

        if (! $git instanceof SourceGit || ! $this->connection->files instanceof RepositoryFiles) {
            return null;
        }

        $path = trim($git->rootDirectory.'/'.VercelJson::FILE, '/');
        $content = $this->connection->files->read($git, $path);

        if ($content === null) {
            return null;
        }

        try {
            return VercelJson::parse($content);
        } catch (ConfigFileInvalid $e) {
            $this->warn((SourceValues::string($project, 'name') ?? 'A project').': '.$e->getMessage());

            return null;
        }
    }

    /**
     * Records of a zone Vercel hosts, as "TYPE name value" lines.
     *
     * @return list<string>
     *
     * @throws SourceReaderFailed
     */
    private function records(string $teamId, string $apex): array
    {
        $key = $teamId.'|'.$apex;

        if (! is_array($this->entry('records', $key))) {
            $lines = [];

            foreach (SourceValues::rows($this->get('/v4/domains/'.rawurlencode($apex).'/records', $teamId, ['limit' => VercelApi::PAGE]) ?? [], 'records') as $record) {
                $type = SourceValues::string($record, 'type');
                $value = SourceValues::string($record, 'value');

                if ($type !== null && $value !== null) {
                    $lines[] = $type.' '.(SourceValues::string($record, 'name') ?? '@').' '.$value;
                }
            }

            $this->put('records', $key, $lines);
        }

        return array_values(array_filter($this->arrayOr($this->entry('records', $key)) ?? [], is_string(...)));
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<array-key, mixed>|null
     *
     * @throws SourceReaderFailed
     */
    private function get(string $path, ?string $teamId, array $query = []): ?array
    {
        $answer = $this->api->get($this->connection, $path, $teamId, $query);
        $this->state['requests'] = $this->done() + 1;

        return $answer;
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
