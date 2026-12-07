<?php

declare(strict_types=1);

namespace App\Queries\Imports;

use App\Data\Blueprints\BlueprintPreviewData;
use App\Data\Imports\ImportPlan;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\Pages\ImportCountsData;
use App\Data\Imports\Pages\ImportPlanPageData;
use App\Data\Imports\Pages\ImportPlanStatsData;
use App\Data\Imports\Pages\ImportRepositoryData;
use App\Data\Imports\Pages\ImportSourceEnvironmentData;
use App\Data\Imports\Pages\ImportSourceItemData;
use App\Data\Imports\Pages\ImportSourceProjectData;
use App\Data\Imports\PlannedEnvironment;
use App\Data\Imports\PlannedProject;
use App\Data\Imports\PlannedService;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceTemplateVariable;
use App\Data\Imports\SourceVariable;
use App\Enums\Git\GitConnectionStatus;
use App\Enums\Imports\ImportPlanStep;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Imports\PlannedServiceStatus;
use App\Enums\ServiceKind;
use App\Models\Git\GitHubRepository;
use App\Models\Git\GitRepository;
use App\Models\Imports\ImportRun;
use App\Models\Team;
use App\Models\User;
use App\Services\Imports\ImportPlans;
use App\Services\Imports\ImportVault;
use App\Support\Blueprints\BlueprintPreview;
use App\Support\Imports\StartRules;

/**
 * Props of `imports/plan` (docs/25 §6.3 Choose and Review): the source's
 * projects as cards with what the plan does with each item, the plan for
 * the current choices (value-free), its numbers, and whether it can start.
 * Names, kinds and counts only; values never leave the vault.
 */
final readonly class ImportPlanPage
{
    public function __construct(
        private ImportRunHeader $header,
        private ImportVault $vault,
        private ImportPlans $plans,
        private ImportServers $servers,
    ) {}

    public function for(ImportRun $run, User $user, ImportPlanStep $step): ImportPlanPageData
    {
        $inventory = $this->vault->inventory($run) ?? new SourceInventory(source: ImportSourceKind::from($run->source_kind), account: '', readAt: '');
        $plan = $run->plan ?? $this->plans->plan($run, $run->choices)->plan;
        $servers = $this->servers->for(Team::query()->findOrFail($run->team_id));
        $blocked = $servers === [] ? 'Add a server that runs apps first. Your choices stay as they are.' : StartRules::blocked($plan);

        return new ImportPlanPageData(
            run: $this->header->for($run, $user),
            step: $step,
            counts: $this->counts($inventory),
            projects: $this->projects($inventory, $plan, $run),
            warnings: $plan->warnings,
            plan: $plan,
            choices: $run->choices,
            stats: $this->stats($plan),
            canStart: $blocked === null,
            startBlocked: $blocked,
            servers: $servers,
            previews: array_combine(
                array_map(static fn (PlannedProject $project): string => $project->key, $plan->projects),
                array_map(static fn (PlannedProject $project): BlueprintPreviewData => BlueprintPreview::of($project->blueprint), $plan->projects),
            ),
            repositories: array_any($plan->questions, static fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::PickRepository) ? $this->repositories($run->team_id) : [],
        );
    }

    /**
     * The repositories new services can build from: GitHub installations
     * that aren't removed and active git connections.
     *
     * @return list<ImportRepositoryData>
     */
    private function repositories(int $teamId): array
    {
        $github = GitHubRepository::query()->where('team_id', $teamId)->whereRelation('installation', 'removed_at')->orderBy('full_name')->get(['public_id', 'full_name']);
        $git = GitRepository::query()->where('team_id', $teamId)->whereRelation('gitConnection', 'status', GitConnectionStatus::Active->value)->orderBy('full_name')->get(['public_id', 'full_name']);

        return [
            ...$github->map(static fn (GitHubRepository $repository): ImportRepositoryData => new ImportRepositoryData($repository->public_id, $repository->full_name))->all(),
            ...$git->map(static fn (GitRepository $repository): ImportRepositoryData => new ImportRepositoryData($repository->public_id, $repository->full_name))->all(),
        ];
    }

    private function counts(SourceInventory $inventory): ImportCountsData
    {
        $apps = $databases = $domains = $environments = 0;

        foreach ($inventory->projects as $project) {
            foreach ($project->environments as $environment) {
                if ($environment !== $project->production()) {
                    $environments += $environment->ephemeral ? 0 : 1;

                    continue;
                }

                $apps += count($environment->services);
                $databases += count($environment->databases);

                foreach ($environment->services as $service) {
                    $domains += count(array_filter($service->domains, static fn (SourceDomain $domain): bool => ! $domain->generated));
                }
            }
        }

        return new ImportCountsData(count($inventory->projects), $apps, $databases, $domains, $environments);
    }

    /**
     * @return list<ImportSourceProjectData>
     */
    private function projects(SourceInventory $inventory, ImportPlan $plan, ImportRun $run): array
    {
        $planned = [];

        foreach ($plan->services as $service) {
            $planned[$service->ref] = $service;
        }

        $persistent = array_map(static fn (PlannedEnvironment $environment): string => $environment->source, $plan->environments);
        $cards = [];

        foreach ($inventory->projects as $project) {
            $production = $project->production();
            $items = [];

            foreach ($production->services ?? [] as $service) {
                $items[] = $this->item($service, $planned[$service->ref] ?? null);
            }

            foreach ($production->databases ?? [] as $database) {
                $items[] = $this->item($database, $planned[$database->ref] ?? null);
            }

            $cards[] = new ImportSourceProjectData(
                ref: $project->ref,
                name: $project->name,
                chosen: $run->choices->chooses($project->ref),
                environments: array_map(static fn (SourceEnvironment $environment): ImportSourceEnvironmentData => new ImportSourceEnvironmentData(
                    ref: $environment->ref,
                    name: $environment->name,
                    production: $environment === $production,
                    persistent: in_array($environment->ref, $persistent, true),
                    preview: $environment->ephemeral,
                ), $project->environments),
                items: $items,
            );
        }

        return $cards;
    }

    private function item(SourceService|SourceDatabase $item, ?PlannedService $planned): ImportSourceItemData
    {
        $variables = $item instanceof SourceService ? [...$item->variables, ...array_map(static fn (SourceTemplateVariable $variable): SourceVariable => $variable->variable, array_filter($item->template->variables ?? [], static fn (SourceTemplateVariable $variable): bool => $variable->expression === null))] : [];

        return new ImportSourceItemData(
            ref: $item->ref,
            name: $item->name,
            kind: $item instanceof SourceService ? $item->kind->value : 'database',
            engine: $item instanceof SourceDatabase ? $item->engine : null,
            status: $planned->status ?? PlannedServiceStatus::LeftOut,
            reason: $planned?->reason,
            project: $planned?->project,
            variables: count($variables),
            unknownValues: count(array_filter($variables, static fn (SourceVariable $variable): bool => ! $variable->readable)),
            domains: $item instanceof SourceService ? count(array_filter($item->domains, static fn (SourceDomain $domain): bool => ! $domain->generated)) : 0,
            template: $item instanceof SourceService ? $item->template?->id : null,
        );
    }

    private function stats(ImportPlan $plan): ImportPlanStatsData
    {
        $imported = array_values(array_filter($plan->services, static fn (PlannedService $service): bool => $service->status->isImported()));
        $crons = 0;
        $noted = [];

        foreach ($plan->projects as $project) {
            foreach ($project->blueprint->services as $service) {
                $crons += $service->kind === ServiceKind::Cron ? 1 : 0;

                if ($service->notes !== []) {
                    $noted[$project->key.'|'.$service->key] = true;
                }
            }
        }

        $unchanged = count(array_filter($imported, static fn (PlannedService $service): bool => $service->status === PlannedServiceStatus::Ready
            && ! isset($noted[$service->project.'|'.$service->key])));

        return new ImportPlanStatsData(
            projects: count($plan->projects),
            environments: count($plan->environments),
            apps: count(array_filter($imported, static fn (PlannedService $service): bool => ! $service->database)),
            databases: count(array_filter($imported, static fn (PlannedService $service): bool => $service->database)),
            crons: $crons,
            volumes: count($plan->volumes),
            domains: count($plan->domains),
            expectedBytes: $plan->expectedBytes(),
            unchanged: $unchanged,
            imported: count($imported),
        );
    }
}
