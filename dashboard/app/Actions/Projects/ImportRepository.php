<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Canvas\AddService;
use App\Actions\Previews\UpdatePreviewSettings;
use App\Actions\Services\UpdateServiceSettings;
use App\Actions\Variables\CreateVariable;
use App\Contracts\Git\SourceRepository;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Canvas\AddServiceData;
use App\Data\Environments\EnvironmentTriggers;
use App\Data\Previews\PreviewSettingsInput;
use App\Data\Projects\CreateProjectData;
use App\Data\Projects\ImportAppData;
use App\Data\Projects\ImportDatabaseData;
use App\Data\Projects\ImportRepositoryData;
use App\Data\Projects\ImportVariableData;
use App\Data\Services\UpdateServiceSettingsData;
use App\Data\Variables\VariableInput;
use App\Data\Variables\VariableTargetData;
use App\Enums\AuditAction;
use App\Enums\Git\GitProviderKind;
use App\Enums\ServiceKind;
use App\Enums\VariableType;
use App\Exceptions\DomainRuleViolation;
use App\Models\Environment;
use App\Models\Previews\PreviewSettings;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Services\Git\GitProviders;
use App\Support\External\ExternalCatalog;
use App\Support\External\ExternalMatch;
use App\Support\External\ExternalMatcher;
use App\Support\External\ExternalPresetDefinition;
use App\Support\Git\GitRef;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * "Import a repository" (flows.md §3) in one transaction: the project (named
 * by the user, production tracking the picked branch), one service per
 * picked app (monorepo apps with their root directory), the picked databases
 * and a connection from every app that uses one (framework-aware variable
 * names), plus the variables filled in or pasted on the page, commands that
 * replace the detected ones, and previews when they were switched on.
 * Deploying is the caller's next step: a brand-new project deploys directly,
 * without a staged review (maintainer decision 2026-10-19).
 */
final readonly class ImportRepository
{
    public function __construct(
        private CreateProject $createProject,
        private AddService $addService,
        private CreateImportedDatabase $createDatabase,
        private CreateImportedVariables $createVariables,
        private CreateVariable $createVariable,
        private UpdateServiceSettings $updateSettings,
        private UpdatePreviewSettings $updatePreviews,
        private RecordAuditEvent $audit,
        private GitProviders $providers,
    ) {}

    /**
     * @throws DomainRuleViolation
     */
    public function handle(Team $team, ImportRepositoryData $data, User $user, AuditActor $actor): Project
    {
        $repository = $this->providers->repository($team, $data->repository);

        if (! $repository instanceof SourceRepository) {
            throw DomainRuleViolation::on('repository', 'Pick a repository one of the team’s git connections can access.');
        }

        if (! GitRef::isValid('refs/heads/'.$data->branch)) {
            throw DomainRuleViolation::on('branch', 'Enter a valid branch name.');
        }

        $roots = array_map(static fn (ImportAppData $app): string => trim((string) $app->rootDirectory, '/'), $data->apps);

        if (count(array_unique($roots)) !== count($roots)) {
            throw DomainRuleViolation::on('apps', 'Each app needs its own folder.');
        }

        if ($data->previews && $repository->repositoryRef()->provider === GitProviderKind::Git) {
            throw DomainRuleViolation::on('previews', 'Previews need a connection to the repository’s git host.');
        }

        $externals = $this->externals($data);

        return DB::transaction(function () use ($team, $data, $user, $actor, $repository, $roots, $externals): Project {
            $project = $this->createProject->handle($team, new CreateProjectData($data->name), $actor);
            $production = $project->production()->sole();
            $production->forceFill(['triggers' => new EnvironmentTriggers(branch: $data->deployOnPush ? $data->branch : null)])->save();

            /** @var array<string, array{service: Service, framework: string|null}> $apps root directory => service */
            $apps = [];

            foreach ($data->apps as $index => $app) {
                $service = $this->add($project, $production, $user, $actor, [
                    'name' => $app->name,
                    'kind' => ServiceKind::App,
                    'repository' => $repository->repositoryPublicId(),
                    // Without deploys on push the source names the branch: a branch of its own would deploy on push again (DeployBranch).
                    'branch' => $data->deployOnPush ? $data->branch : null,
                    'rootDirectory' => $roots[$index] === '' ? null : $roots[$index],
                    'port' => $app->port,
                    'startCommand' => $app->startCommand,
                ], 'apps.'.$index);

                if (! $data->deployOnPush) {
                    $service->forceFill(['source' => $repository->gitSource($roots[$index], $data->branch)])->save();
                }

                $this->buildCommands($service, $production, $app);
                $apps[$roots[$index]] = [
                    'service' => $service,
                    'framework' => $app->framework === null ? null : strtolower($app->framework),
                ];

                foreach ($app->processes as $p => $process) {
                    $this->add($project, $production, $user, $actor, [
                        'name' => $process->name,
                        'kind' => $process->kind,
                        'parentServiceId' => $service->public_id,
                        'startCommand' => $process->command,
                        'schedule' => $process->schedule,
                    ], 'apps.'.$index.'.processes.'.$p);
                }
            }

            foreach ($data->databases as $index => $database) {
                $uses = array_unique(array_map(static fn (?string $root): string => trim($root ?? '', '/'), $database->connectTo));
                $this->createDatabase->handle($project, $production, $database, array_values(array_intersect_key($apps, array_flip($uses))), 'databases.'.$index, $user, $actor);
            }

            // After the databases, so a value can reference them.
            foreach ($data->apps as $index => $app) {
                $service = $apps[trim((string) $app->rootDirectory, '/')]['service'];

                // Not the values an outside service node holds instead (D162, referenced below).
                $variables = array_values(array_filter($app->variables, static fn (ImportVariableData $variable): bool => ! array_any(
                    $externals,
                    static fn (array $external): bool => isset($external['refs'][$index][$variable->key]),
                )));
                $this->createVariables->handle($project, $production, $service, $variables, 'apps.'.$index.'.variables', $user, $actor);
            }

            if ($data->previews) {
                $this->enablePreviews($project, $user, $actor);
            }

            // Outside services the `.env.example` names (D162): one node per
            // provider, connected to the apps that kept it, holding the
            // values filled in on the page; those apps reference it.
            foreach ($externals as $presetId => $external) {
                $connect = array_map(static fn (int $index): string => $apps[$roots[$index]]['service']->public_id, array_keys($external['apps']));
                $node = $this->add($project, $production, $user, $actor, [
                    'name' => ExternalCatalog::get($presetId)->defaultName(),
                    'kind' => ServiceKind::External,
                    'preset' => $presetId,
                    'values' => $external['fields'],
                    'connectTo' => $connect,
                ], 'apps.'.array_key_first($external['apps']).'.externals');

                foreach ($external['refs'] as $index => $refs) {
                    foreach ($refs as $key => $row) {
                        $this->createVariable->handle($project, $apps[$roots[$index]]['service'], new VariableInput(
                            key: $key,
                            value: '${{'.$node->slug.'.'.$row.'}}',
                            type: VariableType::Config,
                            targets: [VariableTargetData::environment($production->public_id)],
                        ), $user, $actor);
                    }
                }
            }

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ProjectImported,
                actor: $actor,
                teamId: $team->id,
                subjectType: 'project',
                subjectId: $project->public_id,
                meta: [
                    'repository' => $repository->repositoryFullName(),
                    'provider' => $repository->repositoryRef()->provider->value,
                    'branch' => $data->branch,
                    'apps' => count($data->apps),
                    'processes' => array_sum(array_map(static fn (ImportAppData $app): int => count($app->processes), $data->apps)),
                    'databases' => array_map(static fn (ImportDatabaseData $database): string => $database->engine->value, $data->databases),
                    'externals' => array_keys($externals),
                ],
            ));

            return $project;
        });
    }

    /** Its own install and build command; the other build settings keep their defaults. */
    private function buildCommands(Service $service, Environment $production, ImportAppData $app): void
    {
        $install = trim((string) $app->installCommand);
        $build = trim((string) $app->buildCommand);

        if ($install === '' && $build === '') {
            return;
        }

        $instance = ServiceInstance::query()->where('service_id', $service->id)->where('environment_id', $production->id)->sole();
        $settings = clone $instance->build;
        $settings->installCommand = $install === '' ? null : $install;
        $settings->buildCommand = $build === '' ? null : $build;

        $this->updateSettings->handle($instance, new UpdateServiceSettingsData(build: $settings));
    }

    /** The default preview settings with previews on, for people who may change the project's settings. */
    private function enablePreviews(Project $project, User $user, AuditActor $actor): void
    {
        Gate::forUser($user)->authorize('update', $project);
        $defaults = PreviewSettings::forProject($project)->refresh();

        $this->updatePreviews->handle($project, new PreviewSettingsInput(
            enabled: true,
            baseEnvironmentId: null,
            targetBranches: $defaults->target_branches,
            requiredLabel: $defaults->required_label,
            maxConcurrent: $defaults->max_concurrent,
            expiryDays: $defaults->expiry_days,
            forkPolicy: $defaults->fork_policy,
            protection: $defaults->protection,
            allowProductionClone: $defaults->allow_production_clone,
        ), $user, $actor);
    }

    /**
     * The outside services the apps kept (D162), by preset: which apps,
     * the values filled in on the page that complete it (the first app's
     * that do) and, for the apps whose values went into it, which of
     * their variables become references to which row. Values in memory.
     *
     * @return array<string, array{apps: array<int, true>, fields: array<string, string>, refs: array<int, array<string, string>>}>
     */
    private function externals(ImportRepositoryData $data): array
    {
        $externals = [];

        foreach ($data->apps as $index => $app) {
            $kept = array_values(array_filter(array_unique($app->externals), static fn (string $id): bool => ExternalCatalog::find($id) instanceof ExternalPresetDefinition && ! ExternalCatalog::get($id)->isValues()));

            if ($kept === []) {
                continue;
            }

            $values = [];

            foreach ($app->variables as $variable) {
                if ($variable->value !== null && $variable->value !== '') {
                    $values[$variable->key] = $variable->value;
                }
            }

            foreach ($kept as $id) {
                $externals[$id] ??= ['apps' => [], 'fields' => [], 'refs' => []];
                $externals[$id]['apps'][$index] = true;
                $match = array_find($values === [] ? [] : ExternalMatcher::match($values, [ExternalCatalog::get($id)]), static fn (ExternalMatch $match): bool => $match->complete());

                if ($match instanceof ExternalMatch && ($externals[$id]['fields'] === [] || $externals[$id]['fields'] == $match->fields)) {
                    $externals[$id]['fields'] = $match->fields;
                    $externals[$id]['refs'][$index] = $match->refs;
                }
            }
        }

        return $externals;
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws DomainRuleViolation
     */
    private function add(Project $project, Environment $environment, User $user, AuditActor $actor, array $input, string $field): Service
    {
        try {
            return $this->addService->handle($project, $environment, AddServiceData::from([
                'repository' => null, 'branch' => null, 'rootDirectory' => null, 'image' => null, 'port' => null,
                'engine' => null, 'version' => null, 'parentServiceId' => null, 'startCommand' => null, 'position' => null,
                'connectTo' => null, 'preset' => null, 'values' => null, 'schedule' => null,
                ...$input,
            ]), $user, $actor);
        } catch (DomainRuleViolation $e) {
            // Point the message at the app or database it came from.
            throw DomainRuleViolation::on($field.'.name', $e->getMessage());
        }
    }
}
