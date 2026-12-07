<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Data\Imports\ImportChoices;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceInventory;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Models\Domain;
use App\Models\Imports\ImportRun;
use App\Models\Project;
use App\Models\Registry\RegistryCredential;
use App\Models\Service;
use App\Models\Team;
use App\Queries\Imports\ImportServers;
use App\Services\Git\ConnectedRepositoryLookup;
use App\Services\Templates\TemplateCatalog;
use App\Support\Git\PublicRepositoryUrl;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\PlannerContext;
use App\Support\Imports\PlanResult;
use App\Support\Imports\SealedValues;
use App\Support\Templates\TemplateDefinition;
use LogicException;

/**
 * Computes a run's plan (docs/25 §3): reads what the planner needs from
 * the database (the team's servers, repositories its git connections
 * reach, registries with sign-in details, taken names and domains, what an
 * earlier import created) and calls the pure planner with the run's
 * inventory and vault.
 */
final readonly class ImportPlans
{
    /** Hosts of providers whose repositories are named `owner/name` without a URL. */
    private const array HOSTS = ['github' => 'github.com', 'gitlab' => 'gitlab.com', 'bitbucket' => 'bitbucket.org'];

    public function __construct(
        private ImportVault $vault,
        private ImportServers $servers,
        private ConnectedRepositoryLookup $repositories,
        private TemplateCatalog $templates,
        private SameHostServers $sameHost,
    ) {}

    /**
     * @throws LogicException when the run has no inventory (still reading, or purged)
     */
    public function plan(ImportRun $run, ImportChoices $choices, ?SealedValues $values = null): PlanResult
    {
        $inventory = $this->vault->inventory($run) ?? throw new LogicException('The import has no inventory.');

        return ImportPlanner::plan($inventory, $values ?? $this->vault->values($run), $choices, $this->context($run, $inventory));
    }

    public function context(ImportRun $run, SourceInventory $inventory): PlannerContext
    {
        $team = Team::query()->findOrFail($run->team_id);
        $scope = self::scope($run);
        $servers = $this->servers->for($team);

        return new PlannerContext(
            engines: DatabaseEngines::fromConfig(),
            servers: $servers,
            replicaMemoryMb: config()->integer('launchroom.scheduling.replica_memory_mb'),
            repositories: $this->repositories($team, $inventory),
            registries: $this->strings(RegistryCredential::query()->where('team_id', $team->id)->pluck('host')->map(static fn (mixed $host): mixed => is_string($host) ? strtolower($host) : null)->all()),
            projectNames: $this->strings(Project::query()->where('team_id', $team->id)->pluck('name')->all()),
            hostnames: $this->strings(Domain::query()->pluck('hostname')->all()),
            imported: $this->strings(Service::query()
                ->where('team_id', $team->id)
                ->whereNotNull('imported_from')
                ->where('imported_from->source', $run->source_kind)
                ->when($scope !== null, static fn ($query) => $query->where('imported_from->scope', $scope))
                ->selectRaw("imported_from->>'ref' as ref")
                ->pluck('ref')
                // A Compose stack's services carry `<stack ref>#<service>`: the stack counts as imported.
                ->map(static fn (mixed $ref): mixed => is_string($ref) ? explode('#', $ref, 2)[0] : null)
                ->all()),
            scope: $scope,
            templates: $this->templates($inventory),
            sameHostServer: $this->sameHost->for($run, $servers),
        );
    }

    /**
     * The built-in templates the inventory's template services become.
     *
     * @return array<string, TemplateDefinition>
     */
    private function templates(SourceInventory $inventory): array
    {
        $templates = [];

        foreach ($inventory->projects as $project) {
            foreach ($project->environments as $environment) {
                foreach ($environment->services as $service) {
                    $id = $service->template?->id;
                    $definition = $id === null || isset($templates[$id]) ? null : $this->templates->template($id);

                    if ($definition instanceof TemplateDefinition) {
                        $templates[(string) $id] = $definition;
                    }
                }
            }
        }

        return $templates;
    }

    /** What `services.imported_from.scope` holds for this source: its account scope, else the panel's address. */
    public static function scope(ImportRun $run): ?string
    {
        $source = $run->source;

        return $source === null ? null : ($source->scope ?? $source->base_url);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private function strings(array $values): array
    {
        return array_values(array_unique(array_filter($values, is_string(...))));
    }

    /**
     * The repositories of the inventory the team's git connections reach.
     *
     * @return array<string, string> SourceGit::lookupKey() => picker repository id
     */
    private function repositories(Team $team, SourceInventory $inventory): array
    {
        $found = [];

        foreach ($inventory->projects as $project) {
            foreach ($project->environments as $environment) {
                foreach ($environment->services as $service) {
                    $git = $service->git;

                    if (! $git instanceof SourceGit || array_key_exists($git->lookupKey(), $found)) {
                        continue;
                    }

                    $url = $this->url($git);
                    $repository = $url instanceof PublicRepositoryUrl ? $this->repositories->find($team, $url) : null;
                    $found[$git->lookupKey()] = $repository?->repositoryPublicId();
                }
            }
        }

        return array_filter($found, is_string(...));
    }

    private function url(SourceGit $git): ?PublicRepositoryUrl
    {
        if (str_contains($git->repository, '://')) {
            return PublicRepositoryUrl::tryParse($git->repository);
        }

        $host = self::HOSTS[strtolower($git->provider)] ?? null;

        return $host === null ? null : PublicRepositoryUrl::tryParse("https://{$host}/".trim($git->repository, '/'));
    }
}
