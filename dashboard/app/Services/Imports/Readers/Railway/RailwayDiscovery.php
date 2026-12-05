<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Railway;

use App\Contracts\Imports\DiscoveryProgress;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;

/**
 * Railway discovery as resumable steps (docs/25 §2.2): the token's
 * account, the projects of each workspace, each project's structure, then
 * variables, domains and TCP proxies per few services of an environment.
 * Each step's answer lands in `$state` before the next request, values
 * sealed into the vault with only their refs in the state, so a rate limit
 * between two steps loses nothing: the run pauses with `$state` as its
 * checkpoint and continues from the first missing step.
 *
 * State (JSON, refs only):
 * - `account`: {name, kind: account|workspace, workspaces: [{id, name}]}
 * - `projects`: [{id, name, workspace}] once every page is listed
 * - `structure`: projectId => the `project` answer (names, ids, commands, images), or null when it can't be read
 * - `environments`: "projectId|environmentId|chunk" => {shared?: vars, services: serviceId => {vars, domains, tcp}};
 *   vars are key => [value ref|null, template ref|null]
 */
final class RailwayDiscovery
{
    /** @var list<string> */
    public array $warnings = [];

    /**
     * @param  array<string, mixed>  $state
     */
    public function __construct(
        private readonly RailwayApi $api,
        private readonly SourceConnection $connection,
        private readonly SealedValues $values,
        private readonly DiscoveryProgress $progress,
        public array $state = [],
    ) {
        $this->warnings = array_values(array_filter(is_array($this->state['warnings'] ?? null) ? $this->state['warnings'] : [], is_string(...)));
    }

    /**
     * Runs every step that hasn't run yet.
     *
     * @throws SourceReaderFailed a rate limit (with when to resume) or another failure
     */
    public function run(): void
    {
        $this->account();
        $this->projects();

        foreach ($this->projectList() as $project) {
            $this->structure($project['id']);
        }

        foreach ($this->projectList() as $project) {
            foreach ($this->chunks($project['id']) as $key => [$environmentId, $serviceIds, $shared]) {
                $this->environment($key, $project['id'], $environmentId, $serviceIds, $shared);
            }
        }
    }

    /** Requests made so far (for the progress line and the checkpoint). */
    public function done(): int
    {
        return 1 + (isset($this->state['projects']) ? 1 : 0) + count($this->array('structure')) + count($this->array('environments'));
    }

    /** Requests the whole discovery takes, as far as known yet. */
    public function total(): ?int
    {
        if (! isset($this->state['projects'])) {
            return null;
        }

        $total = 2 + count($this->projectList());

        foreach ($this->projectList() as $project) {
            $total += count($this->chunks($project['id']));
        }

        return $total;
    }

    /**
     * The token's account and the workspaces it reaches.
     *
     * @return array<array-key, mixed>
     *
     * @throws SourceReaderFailed
     */
    public function account(): array
    {
        if (is_array($this->state['account'] ?? null)) {
            return $this->state['account'];
        }

        $answer = $this->api->query($this->connection, 'account', RailwayQueries::ACCOUNT);
        $token = $answer['data']['apiToken'] ?? null;

        if (! is_array($token)) {
            throw new SourceReaderFailed(SourceFailureReason::Unauthorized, RailwayApi::rejected());
        }

        $workspaces = [];

        foreach (is_array($token['workspaces'] ?? null) ? $token['workspaces'] : [] as $workspace) {
            if (is_array($workspace) && is_string($workspace['id'] ?? null)) {
                $workspaces[] = ['id' => $workspace['id'], 'name' => is_string($workspace['name'] ?? null) ? $workspace['name'] : $workspace['id']];
            }
        }

        $me = $answer['data']['me'] ?? null;
        $account = is_array($me)
            ? ['name' => is_string($me['name'] ?? null) && $me['name'] !== '' ? $me['name'] : (is_string($me['email'] ?? null) ? $me['email'] : 'Railway'), 'kind' => 'account', 'workspaces' => $workspaces]
            : ['name' => $workspaces[0]['name'] ?? 'Railway workspace', 'kind' => 'workspace', 'workspaces' => $workspaces];

        $this->state['account'] = $account;
        $this->report(DiscoveryPhase::Projects);

        return $account;
    }

    /**
     * @return list<array{id: string, name: string, workspace: ?string}>
     */
    public function projectList(): array
    {
        $projects = [];

        foreach (is_array($this->state['projects'] ?? null) ? $this->state['projects'] : [] as $project) {
            if (is_array($project) && is_string($project['id'] ?? null)) {
                $projects[] = ['id' => $project['id'], 'name' => is_string($project['name'] ?? null) ? $project['name'] : $project['id'], 'workspace' => is_string($project['workspace'] ?? null) ? $project['workspace'] : null];
            }
        }

        return $projects;
    }

    /**
     * Every project of the workspaces in scope, page by page.
     *
     * @throws SourceReaderFailed
     */
    private function projects(): void
    {
        if (isset($this->state['projects'])) {
            return;
        }

        $account = $this->account();
        $workspaces = array_values(array_filter(
            is_array($account['workspaces'] ?? null) ? $account['workspaces'] : [],
            fn (mixed $workspace): bool => is_array($workspace) && ($this->connection->scope === null || ($workspace['id'] ?? null) === $this->connection->scope),
        ));
        $projects = [];

        foreach ($workspaces === [] ? [null] : $workspaces as $workspace) {
            $after = null;

            do {
                $variables = ['first' => RailwayQueries::PAGE] + ($workspace === null ? [] : ['workspaceId' => $workspace['id']]) + ($after === null ? [] : ['after' => $after]);
                $page = $this->api->query($this->connection, 'projects', RailwayQueries::PROJECTS, $variables)['data']['projects'] ?? null;
                $page = is_array($page) ? $page : [];

                foreach (is_array($page['edges'] ?? null) ? $page['edges'] : [] as $edge) {
                    $node = is_array($edge) && is_array($edge['node'] ?? null) ? $edge['node'] : null;

                    if ($node !== null && is_string($node['id'] ?? null)) {
                        $projects[$node['id']] = ['id' => $node['id'], 'name' => is_string($node['name'] ?? null) ? $node['name'] : $node['id'], 'workspace' => $workspace['name'] ?? null];
                    }
                }

                $info = is_array($page['pageInfo'] ?? null) ? $page['pageInfo'] : [];
                $after = ($info['hasNextPage'] ?? false) === true && is_string($info['endCursor'] ?? null) ? $info['endCursor'] : null;
            } while ($after !== null);
        }

        $this->state['projects'] = array_values($projects);
        $this->report(DiscoveryPhase::Projects);
    }

    /**
     * @throws SourceReaderFailed
     */
    private function structure(string $projectId): void
    {
        $structure = $this->array('structure');

        if (array_key_exists($projectId, $structure)) {
            return;
        }

        $answer = $this->api->query($this->connection, 'project', RailwayQueries::PROJECT, ['id' => $projectId]);
        $project = $answer['data']['project'] ?? null;

        if (! is_array($project)) {
            $this->warn('launchroom can’t read one of the projects with this token, so it is left out.');
        }

        if (is_array($project) && is_array($project['services'] ?? null) && is_array($project['services']['pageInfo'] ?? null) && ($project['services']['pageInfo']['hasNextPage'] ?? false) === true) {
            $this->warn('A project has more than 100 services; launchroom reads the first 100.');
        }

        $structure[$projectId] = is_array($project) ? $project : null;
        $this->state['structure'] = $structure;
        $this->report(DiscoveryPhase::Services);
    }

    /**
     * The environment documents a project needs: long-lived environments
     * only (pull request environments become preview settings), a few
     * services per document, the shared variables with the first.
     *
     * @return array<string, array{string, list<string>, bool}>
     */
    private function chunks(string $projectId): array
    {
        $project = $this->array('structure')[$projectId] ?? null;
        $chunks = [];

        foreach (is_array($project) ? RailwayInventory::nodes($project['environments'] ?? null) : [] as $environment) {
            if (($environment['isEphemeral'] ?? false) === true || ! is_string($environment['id'] ?? null)) {
                continue;
            }

            $serviceIds = [];

            foreach (RailwayInventory::nodes($environment['serviceInstances'] ?? null) as $instance) {
                if (is_string($instance['serviceId'] ?? null)) {
                    $serviceIds[] = $instance['serviceId'];
                }
            }

            $groups = $serviceIds === [] ? [[]] : array_chunk($serviceIds, RailwayQueries::SERVICES_PER_DOCUMENT);

            foreach ($groups as $n => $group) {
                $chunks["{$projectId}|{$environment['id']}|{$n}"] = [$environment['id'], $group, $n === 0];
            }
        }

        return $chunks;
    }

    /**
     * @param  list<string>  $serviceIds
     *
     * @throws SourceReaderFailed
     */
    private function environment(string $key, string $projectId, string $environmentId, array $serviceIds, bool $shared): void
    {
        $environments = $this->array('environments');

        if (array_key_exists($key, $environments)) {
            return;
        }

        [$document, $variables] = RailwayQueries::environment($projectId, $environmentId, $serviceIds, $shared);
        $data = $this->api->query($this->connection, 'environment', $document, $variables)['data'];
        $result = ['services' => []];

        if ($shared) {
            $result['shared'] = $this->seal($data['shared'] ?? null, $data['sharedRaw'] ?? null);
        }

        foreach ($serviceIds as $n => $serviceId) {
            $domains = [];
            $tcp = [];
            $answer = is_array($data["d{$n}"] ?? null) ? $data["d{$n}"] : [];

            foreach (['serviceDomains' => true, 'customDomains' => false] as $field => $generated) {
                foreach (is_array($answer[$field] ?? null) ? $answer[$field] : [] as $domain) {
                    if (is_array($domain) && is_string($domain['domain'] ?? null)) {
                        $domains[] = ['domain' => strtolower($domain['domain']), 'port' => is_int($domain['targetPort'] ?? null) ? $domain['targetPort'] : null, 'generated' => $generated];
                    }
                }
            }

            foreach (is_array($data["t{$n}"] ?? null) ? $data["t{$n}"] : [] as $proxy) {
                if (is_array($proxy) && is_string($proxy['domain'] ?? null) && is_int($proxy['proxyPort'] ?? null)) {
                    $tcp[] = ['domain' => strtolower($proxy['domain']), 'port' => $proxy['proxyPort'], 'applicationPort' => is_int($proxy['applicationPort'] ?? null) ? $proxy['applicationPort'] : null];
                }
            }

            $result['services'][$serviceId] = ['vars' => $this->seal($data["v{$n}"] ?? null, $data["u{$n}"] ?? null), 'domains' => $domains, 'tcp' => $tcp];
        }

        $environments[$key] = $result;
        $this->state['environments'] = $environments;
        $this->report(DiscoveryPhase::Variables);
    }

    /**
     * Rendered and unrendered values into the vault: key => [value ref, template ref].
     * A sealed variable comes back without a value; it keeps a null ref.
     *
     * @return array<string, array{?string, ?string}>
     */
    private function seal(mixed $rendered, mixed $unrendered): array
    {
        $rendered = is_array($rendered) ? $rendered : [];
        $unrendered = is_array($unrendered) ? $unrendered : [];
        $vars = [];

        foreach (array_unique([...array_keys($rendered), ...array_keys($unrendered)]) as $key) {
            $value = $rendered[$key] ?? null;
            $template = $unrendered[$key] ?? null;
            $vars[(string) $key] = [
                is_scalar($value) ? $this->values->seal((string) $value) : null,
                is_scalar($template) && is_scalar($value) ? $this->values->seal((string) $template) : null,
            ];
        }

        return $vars;
    }

    private function warn(string $warning): void
    {
        $this->warnings[] = $warning;
        $this->state['warnings'] = array_values(array_unique($this->warnings));
    }

    private function report(DiscoveryPhase $phase): void
    {
        $this->progress->report($phase, $this->done(), $this->total());
    }

    /**
     * @return array<array-key, mixed>
     */
    private function array(string $key): array
    {
        $value = $this->state[$key] ?? [];

        return is_array($value) ? $value : [];
    }
}
