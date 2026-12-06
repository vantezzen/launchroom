<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\Data\Api\Imports\ImportCutoverResource;
use App\Data\Api\Imports\ImportDiscoveryData;
use App\Data\Api\Imports\ImportInventoryDatabaseData;
use App\Data\Api\Imports\ImportInventoryEnvironmentData;
use App\Data\Api\Imports\ImportInventoryProjectData;
use App\Data\Api\Imports\ImportInventoryResource;
use App\Data\Api\Imports\ImportInventoryServiceData;
use App\Data\Api\Imports\ImportInventoryVariableData;
use App\Data\Api\Imports\ImportPlanDataItemData;
use App\Data\Api\Imports\ImportPlanEnvironmentData;
use App\Data\Api\Imports\ImportPlanProjectData;
use App\Data\Api\Imports\ImportPlanResource;
use App\Data\Api\Imports\ImportPlanServiceData;
use App\Data\Api\Imports\ImportRunResource;
use App\Data\Blueprints\BlueprintNote;
use App\Data\Blueprints\BlueprintService;
use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\PlannedEnvironment;
use App\Data\Imports\PlannedProject;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\ImportPlanStep;
use App\Enums\Imports\ImportRunStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Imports\ImportRun;
use App\Models\User;
use App\Queries\Imports\ImportCutoverPage;
use App\Queries\Imports\ImportDiscoverPage;
use App\Queries\Imports\ImportPlanPage;
use App\Queries\Imports\ImportRunPage;
use App\Services\Imports\ImportVault;

/**
 * Imports through the public API (D134, docs/16 §2.2): the same page
 * queries the dashboard renders, reshaped for scripts and the CLI. Names,
 * kinds, keys, counts and steps; values stay in the run's vault.
 */
final readonly class ApiImports
{
    public function __construct(
        private ImportDiscoverPage $discover,
        private ImportRunPage $runs,
        private ImportPlanPage $plans,
        private ImportCutoverPage $cutovers,
        private ImportVault $vault,
    ) {}

    public function run(ImportRun $run, User $user): ImportRunResource
    {
        $reading = $this->discover->for($run, $user);
        $header = $reading->run;
        $started = $run->started_at !== null;
        $page = $started ? $this->runs->for($run, $user) : null;

        return new ImportRunResource(
            id: $header->id,
            status: $header->status,
            finished: ! $run->status->isOpen(),
            sourceKind: $header->sourceKind,
            sourceLabel: $header->sourceLabel,
            account: $header->account,
            source: $header->source,
            createdAt: $header->createdAt,
            startedAt: $header->startedAt,
            finishedAt: $header->finishedAt,
            error: $header->error,
            url: route('imports.show', $run),
            discovery: $run->status === ImportRunStatus::Discovering || ($reading->error !== null && ! $started) ? new ImportDiscoveryData(
                phase: $reading->phase,
                done: $reading->done,
                total: $reading->total,
                resumeAt: $reading->resumeAt,
                failure: $reading->failure,
                missingScopes: $reading->missingScopes,
                reconnect: $reading->reconnect,
            ) : null,
            progress: $page?->progress,
            projects: $page->projects ?? [],
            questions: $page->questions ?? [],
            done: $page?->done,
        );
    }

    /**
     * @throws DomainRuleViolation
     */
    public function inventory(ImportRun $run): ImportInventoryResource
    {
        $inventory = $this->readable($run) ? $this->vault->inventory($run) : null;

        if (! $inventory instanceof SourceInventory) {
            throw DomainRuleViolation::conflict($this->unreadable($run));
        }

        $projects = [];

        foreach ($inventory->projects as $project) {
            $production = $project->production();
            $projects[] = new ImportInventoryProjectData(
                ref: $project->ref,
                name: $project->name,
                chosen: $run->choices->chooses($project->ref),
                environments: array_map(fn (SourceEnvironment $environment): ImportInventoryEnvironmentData => new ImportInventoryEnvironmentData(
                    ref: $environment->ref,
                    name: $environment->name,
                    production: $environment === $production,
                    ephemeral: $environment->ephemeral,
                    services: array_map($this->service(...), $environment->services),
                    databases: array_map($this->database(...), $environment->databases),
                    sharedVariables: array_map($this->variable(...), $environment->sharedVariables),
                ), $project->environments),
            );
        }

        return new ImportInventoryResource(
            source: $inventory->source,
            account: $inventory->account,
            readAt: $inventory->readAt,
            projects: $projects,
            warnings: $inventory->warnings,
        );
    }

    /**
     * @throws DomainRuleViolation
     */
    public function plan(ImportRun $run, User $user): ImportPlanResource
    {
        if ($run->plan === null && ! $this->readable($run)) {
            throw DomainRuleViolation::conflict($this->unreadable($run));
        }

        $page = $this->plans->for($run, $user, ImportPlanStep::Review);
        $plan = $page->plan;

        return new ImportPlanResource(
            run: $run->public_id,
            status: $run->status,
            canStart: $run->status === ImportRunStatus::Planning && $page->canStart,
            startBlocked: $run->status === ImportRunStatus::Planning ? $page->startBlocked : 'This import has started already.',
            stats: $page->stats,
            choices: $page->choices,
            projects: array_map(static fn (PlannedProject $project): ImportPlanProjectData => new ImportPlanProjectData(
                key: $project->key,
                name: $project->name,
                sourceProjects: $project->sourceProjects,
                joinedBecause: $project->joinedBecause,
                services: array_map(static fn (BlueprintService $service): ImportPlanServiceData => new ImportPlanServiceData(
                    key: $service->key,
                    name: $service->name,
                    kind: $service->kind,
                    parent: $service->parent,
                    notes: self::notes($service->notes),
                ), $project->blueprint->services),
                notes: self::notes($project->notes),
                fits: $project->fit->fits,
                serverName: $project->fit->serverName,
                memoryMb: $project->fit->memoryMb,
                diskMb: $project->fit->diskMb,
                problems: $project->fit->problems,
            ), $plan->projects),
            environments: array_map(static fn (PlannedEnvironment $environment): ImportPlanEnvironmentData => new ImportPlanEnvironmentData(
                key: $environment->key,
                project: $environment->project,
                name: $environment->name,
                source: $environment->source,
                notes: self::notes($environment->notes),
            ), $plan->environments),
            items: $plan->services,
            data: array_map(static fn (PlannedDataItem $item): ImportPlanDataItemData => new ImportPlanDataItemData(
                key: $item->key,
                project: $item->project,
                service: $item->service,
                source: $item->source,
                path: $item->path,
                sourceDatabase: $item->sourceDatabase,
                targetDatabase: $item->targetDatabase,
                unlock: $item->unlock,
                expectedBytes: $item->expectedBytes,
                question: $item->question,
                environment: $item->environment,
            ), $plan->data),
            domains: $plan->domains,
            questions: $plan->questions,
            warnings: $plan->warnings,
            servers: $page->servers,
            repositories: $page->repositories,
        );
    }

    public function cutover(ImportRun $run, User $user): ImportCutoverResource
    {
        $page = $this->cutovers->for($run, $user);

        return new ImportCutoverResource(
            run: $run->public_id,
            domains: $page->domains,
            databases: $page->databases,
            lowerTtlHint: $page->lowerTtlHint,
            hints: $page->hints,
        );
    }

    /** The sealed inventory exists: reading finished and the 7 days after the end haven't passed. */
    private function readable(ImportRun $run): bool
    {
        return $run->status !== ImportRunStatus::Discovering && $run->purged_at === null;
    }

    private function unreadable(ImportRun $run): string
    {
        return match (true) {
            $run->status === ImportRunStatus::Discovering => "launchroom is still reading {$run->source_label}. Ask again once the import is planning.",
            $run->purged_at !== null => 'What launchroom read from the old platform was deleted 7 days after the import.',
            default => "launchroom hasn’t read {$run->source_label} yet.",
        };
    }

    private function service(SourceService $service): ImportInventoryServiceData
    {
        return new ImportInventoryServiceData(
            ref: $service->ref,
            name: $service->name,
            kind: $service->kind,
            repository: $service->git?->repository,
            branch: $service->git?->branch,
            image: $service->image?->reference,
            schedule: $service->schedule,
            replicas: $service->replicas,
            domains: array_values(array_map(static fn (SourceDomain $domain): string => $domain->hostname, array_filter($service->domains, static fn (SourceDomain $domain): bool => ! $domain->generated))),
            variables: array_map($this->variable(...), $service->variables),
            unsupported: array_map(static fn (SourceUnsupported $entry): string => $entry->detail, $service->unsupported),
        );
    }

    private function database(SourceDatabase $database): ImportInventoryDatabaseData
    {
        return new ImportInventoryDatabaseData(
            ref: $database->ref,
            name: $database->name,
            engine: $database->engine,
            version: $database->version,
            databases: $database->databases,
            sizeBytes: $database->sizeBytes,
            reachable: $database->access->url !== null && $database->access->public,
            unlock: $database->access->unlock,
            hasBackups: $database->access->backups !== [],
        );
    }

    private function variable(SourceVariable $variable): ImportInventoryVariableData
    {
        return new ImportInventoryVariableData(
            key: $variable->key,
            readable: $variable->readable,
            secret: $variable->secret,
            reference: $variable->references !== [],
            preview: $variable->preview,
        );
    }

    /**
     * @param  list<BlueprintNote>  $notes
     * @return list<string>
     */
    private static function notes(array $notes): array
    {
        return array_map(static fn (BlueprintNote $note): string => $note->message, $notes);
    }
}
