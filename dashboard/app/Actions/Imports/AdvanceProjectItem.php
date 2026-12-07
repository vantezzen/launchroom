<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Deployments\RedeployService;
use App\Actions\Transfers\EndDatabasePreparation;
use App\Actions\Transfers\PrepareDatabaseForImport;
use App\Actions\Variables\ImportVariables;
use App\Data\Audit\AuditActor;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\PlannedEnvironment;
use App\Data\Variables\ImportResult;
use App\Data\Variables\VariableTargetData;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Imports\NeedsYouWait;
use App\Exceptions\DomainRuleViolation;
use App\Exceptions\UnresolvedReferences;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Placement;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Queries\Imports\ImportSlots;
use App\Services\Imports\ImportVault;
use App\Services\Transfers\DatabasePreparations;
use App\Support\Imports\ItemFlow;
use App\Support\Variables\EnvFileWriter;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One step of a project item, or of a persistent environment item (key
 * `env:…`, docs/25 §6.2): create (the blueprint applied without deploying,
 * or the environment copied from production) → prepare (the databases
 * that get data start alone, prepare_import) → wait_for_data (their copies
 * finish; questions that hold back the deploy are answered) → deploy →
 * health → ready. Creating, preparing and deploying take one of the team's
 * project slots (`launchroom.imports.concurrent_projects`).
 */
final readonly class AdvanceProjectItem
{
    public function __construct(
        private CreateImportedProject $createProject,
        private CreateImportedEnvironment $createEnvironment,
        private PrepareDatabaseForImport $prepare,
        private EndDatabasePreparation $endPreparation,
        private DeployEnvironment $deploy,
        private RedeployService $redeploy,
        private ImportVariables $variables,
        private ImportVault $vault,
        private ImportSlots $slots,
    ) {}

    public function handle(ImportRun $run, ImportRunItem $item, User $user): bool
    {
        if ($item->status->isSettled()) {
            return false;
        }

        try {
            return match ($item->step) {
                ImportItemStep::Create => $this->create($run, $item, $user),
                ImportItemStep::Prepare => $this->prepare($run, $item, $user),
                ImportItemStep::WaitForData => $this->waitForData($run, $item, $user),
                ImportItemStep::Deploy, ImportItemStep::Health => $this->deploy($run, $item, $user),
                default => false,
            };
        } catch (DomainRuleViolation|UnresolvedReferences $e) {
            $item->daemon_task_id = null;

            return ItemFlow::to($item, ImportItemStatus::Failed, $e->getMessage());
        }
    }

    private function create(ImportRun $run, ImportRunItem $item, User $user): bool
    {
        $environment = $this->plannedEnvironment($run, $item);

        if ($environment instanceof PlannedEnvironment) {
            $production = $run->items->firstWhere('key', $item->project_key);

            if (! $production instanceof ImportRunItem || in_array($production->status, [ImportItemStatus::Skipped, ImportItemStatus::Cancelled], true)) {
                return ItemFlow::to($item, ImportItemStatus::Skipped, 'Skipped with its project.');
            }

            if ($production->project_id === null) {
                return false;
            }
        }

        if ($item->status === ImportItemStatus::Pending && $this->slots->busy($run->team_id) >= config()->integer('launchroom.imports.concurrent_projects')) {
            return ItemFlow::to($item, ImportItemStatus::Pending, 'Waits for another project of this import to deploy.');
        }

        if ($environment instanceof PlannedEnvironment && $item->state->environmentId === null) {
            $production = $run->items->firstWhere('key', $item->project_key);

            if (! $production instanceof ImportRunItem) {
                throw new LogicException('An environment item without its project item.');
            }

            $this->createEnvironment->handle($run, $item, $environment, $production, $user);
        } elseif (! $environment instanceof PlannedEnvironment && $item->project_id === null) {
            $planned = $run->plan?->project($item->key) ?? throw new LogicException("The plan has no project {$item->key}.");
            $this->createProject->handle($run, $item, $planned, $user);
        }

        ItemFlow::to($item, ImportItemStatus::Running);
        ItemFlow::through($item, ImportItemStep::Prepare);
        $item->save();

        return true;
    }

    private function prepare(ImportRun $run, ImportRunItem $item, User $user): bool
    {
        $instances = $this->databases($run, $item);

        if ($instances === []) {
            ItemFlow::through($item, ImportItemStep::WaitForData);
            $item->save();

            return true;
        }

        $actor = AuditActor::user($user);
        $ready = true;
        $prepared = $item->state->prepared;

        foreach ($instances as $instance) {
            if (DatabasePreparations::importPlacement($instance) instanceof Placement) {
                continue;
            }

            $ready = false;
            $latest = DatabasePreparations::latest($instance);

            if ($latest instanceof Deployment && $latest->status === DeploymentStatus::Failed && $item->started_at !== null && $latest->created_at?->gte($item->started_at) === true && in_array($instance->id, $prepared, true)) {
                return ItemFlow::to($item, ImportItemStatus::Failed, "{$instance->service->name} didn’t start: ".($latest->failure_message ?? 'see its deployment.'));
            }

            $this->prepare->handle($instance, $user, $actor);
            $prepared[] = $instance->id;
        }

        $prepared = array_values(array_unique($prepared));
        $changed = $prepared !== $item->state->prepared;
        $item->state = $item->state->changed(['prepared' => $prepared]);

        if ($ready) {
            ItemFlow::through($item, ImportItemStep::WaitForData);
            $changed = true;
        }

        $changed = ItemFlow::to($item, ImportItemStatus::Running, $ready ? null : 'Starting the databases for the copy.') || $changed;
        $item->save();

        return $changed;
    }

    private function waitForData(ImportRun $run, ImportRunItem $item, User $user): bool
    {
        $actor = AuditActor::user($user);
        $waiting = [];

        foreach ($this->dataItems($run, $item) as $data) {
            $row = $run->items->firstWhere('key', $data->key);

            if ($row instanceof ImportRunItem && ! in_array($row->status, [ImportItemStatus::Done, ImportItemStatus::Skipped, ImportItemStatus::Cancelled], true)) {
                $waiting[] = $row;
            }
        }

        if ($waiting !== []) {
            // The databases keep running alone while their data comes in.
            foreach ($this->databases($run, $item) as $instance) {
                $this->prepare->handle($instance, $user, $actor);
            }

            $failed = array_filter($waiting, static fn (ImportRunItem $row): bool => $row->status === ImportItemStatus::Failed);

            return ItemFlow::to($item, ImportItemStatus::Running, $failed !== [] ? 'Waits for a copy that failed: retry or skip it.' : 'Waits for the data copies.');
        }

        $question = $this->plannedEnvironment($run, $item) instanceof PlannedEnvironment ? null : $this->openDeployQuestion($run, $item);

        if ($question instanceof NeedsYouQuestion) {
            $changed = $item->state->question !== $question->id;
            $item->state = $item->state->changed(['question' => $question->id]);

            return ItemFlow::to($item, ImportItemStatus::Waiting, $question->title) || $changed;
        }

        foreach ($this->databases($run, $item) as $instance) {
            $this->endPreparation->handle($instance);
        }

        if (! $this->plannedEnvironment($run, $item) instanceof PlannedEnvironment) {
            $this->provideValues($run, $item, $user);
        }

        $item->state = $item->state->changed(['question' => null]);
        ItemFlow::to($item, ImportItemStatus::Running);
        ItemFlow::through($item, ImportItemStep::Deploy);
        $item->save();

        return true;
    }

    private function deploy(ImportRun $run, ImportRunItem $item, User $user): bool
    {
        $environment = Environment::query()->find($item->state->environmentId);

        if (! $environment instanceof Environment) {
            return ItemFlow::to($item, ImportItemStatus::Failed, 'The environment was deleted.');
        }

        $changed = false;

        if ($item->state->deployAttempt !== $item->attempts) {
            if ($item->status === ImportItemStatus::Pending && $this->slots->busy($run->team_id) >= config()->integer('launchroom.imports.concurrent_projects')) {
                return ItemFlow::to($item, ImportItemStatus::Pending, 'Waits for another project of this import to deploy.');
            }

            $deployed = $item->state->deployments === []
                ? $this->deploy->handle($environment, $user, AuditActor::user($user), "Imported from {$run->source_label}", DeploymentTrigger::Config)->deployments
                : $this->redeployFailed($item, $user);
            $item->state = $item->state->changed(['deployments' => array_map(static fn (Deployment $deployment): int => $deployment->id, $deployed), 'deployAttempt' => $item->attempts]);
            $item->deployment_id = $deployed[0]->id ?? null;
            ItemFlow::to($item, ImportItemStatus::Running);
            $item->save();
            $changed = true;
        }

        $deployments = Deployment::query()->whereIn('id', $item->state->deployments)->with('serviceInstance.service')->get();
        $failed = $deployments->first(static fn (Deployment $deployment): bool => in_array($deployment->status, [DeploymentStatus::Failed, DeploymentStatus::Cancelled], true));

        if ($failed instanceof Deployment) {
            return ItemFlow::to($item, ImportItemStatus::Failed, "{$failed->serviceInstance->service->name}: ".($failed->failure_message ?? 'the deployment didn’t finish.'));
        }

        $live = [DeploymentStatus::Active, DeploymentStatus::Superseded];
        $checking = [DeploymentStatus::HealthChecking, DeploymentStatus::Ready, DeploymentStatus::Routing, ...$live];

        if ($item->step === ImportItemStep::Deploy && $deployments->every(static fn (Deployment $deployment): bool => in_array($deployment->status, $checking, true))) {
            ItemFlow::through($item, ImportItemStep::Health);
            $item->save();
            $changed = true;
        }

        if ($item->step === ImportItemStep::Health && $deployments->every(static fn (Deployment $deployment): bool => in_array($deployment->status, $live, true))) {
            ItemFlow::through($item, ImportItemStep::Ready);
            ItemFlow::to($item, ImportItemStatus::Done);
            $item->save();
            $changed = true;
        }

        return $changed;
    }

    /**
     * A retry after a failed deploy: the first deploy applied the project, so
     * only what failed is deployed again (its last revision); what went live
     * stays as it is.
     *
     * @return list<Deployment>
     */
    private function redeployFailed(ImportRunItem $item, User $user): array
    {
        $deployments = [];

        foreach (Deployment::query()->whereIn('id', $item->state->deployments)->with('serviceInstance')->get() as $deployment) {
            $deployments[] = in_array($deployment->status, [DeploymentStatus::Failed, DeploymentStatus::Cancelled], true)
                ? $this->redeploy->handle($deployment->serviceInstance, $deployment, $user, AuditActor::user($user), DeploymentTrigger::Config)
                : $deployment;
        }

        return $deployments;
    }

    /**
     * Values pasted for value_unknown questions of this project, written to
     * its production environment before the first deploy (an answer given
     * after the plan was frozen isn't in the blueprint).
     */
    private function provideValues(ImportRun $run, ImportRunItem $item, User $user): void
    {
        $project = Project::query()->find($item->project_id);
        $environment = Environment::query()->find($item->state->environmentId);

        if (! $project instanceof Project || ! $environment instanceof Environment) {
            return;
        }

        $values = null;
        $byService = [];

        foreach ($run->plan->questions ?? [] as $question) {
            if ($question->type !== NeedsYouType::ValueUnknown || $question->project !== $item->key || $question->variable === null
                || $question->answer?->choice !== NeedsYouChoice::ProvideValue) {
                continue;
            }

            $values ??= $this->vault->values($run);
            $value = $values->reveal($question->answer->valueRef);

            if ($value !== null) {
                $byService[$question->service ?? ''][] = EnvFileWriter::line($question->variable, $value);
            }
        }

        foreach ($byService as $key => $lines) {
            $serviceId = $key === '' ? null : ($item->state->services[$key] ?? null);

            if ($key !== '' && $serviceId === null) {
                continue;
            }

            DB::transaction(fn (): ImportResult => $this->variables->handle(
                $project,
                $serviceId === null ? null : Service::query()->findOrFail($serviceId),
                implode('', $lines),
                [VariableTargetData::environment($environment->public_id)],
                $user,
                AuditActor::user($user),
            ));
        }
    }

    private function openDeployQuestion(ImportRun $run, ImportRunItem $item): ?NeedsYouQuestion
    {
        foreach ($run->plan?->open(NeedsYouWait::Deploy) ?? [] as $question) {
            if ($question->project === $item->key) {
                return $question;
            }
        }

        return null;
    }

    /**
     * The planned data items of this item's environment the deploy waits
     * for (a Supabase restore runs after it, {@see PlannedDataItem::afterDeploy()}).
     *
     * @return list<PlannedDataItem>
     */
    private function dataItems(ImportRun $run, ImportRunItem $item): array
    {
        $environment = $this->plannedEnvironment($run, $item)?->key;

        return array_values(array_filter(
            $run->plan->data ?? [],
            static fn (PlannedDataItem $data): bool => $data->project === $item->project_key && $data->environment === $environment && $data->path !== DataPath::Empty && ! $data->afterDeploy(),
        ));
    }

    /**
     * The database instances of this item's environment that get data.
     *
     * @return list<ServiceInstance>
     */
    private function databases(ImportRun $run, ImportRunItem $item): array
    {
        $ids = [];

        foreach ($this->dataItems($run, $item) as $data) {
            $row = $run->items->firstWhere('key', $data->key);
            $id = $item->state->services[$data->service] ?? null;

            if ($id !== null && $row instanceof ImportRunItem && ! in_array($row->status, [ImportItemStatus::Skipped, ImportItemStatus::Cancelled], true)) {
                $ids[$id] = $id;
            }
        }

        if ($ids === [] || $item->state->environmentId === null) {
            return [];
        }

        return array_values(ServiceInstance::query()
            ->where('environment_id', $item->state->environmentId)
            ->whereIn('service_id', array_values($ids))
            ->with('service')
            ->orderBy('id')
            ->get()
            ->all());
    }

    private function plannedEnvironment(ImportRun $run, ImportRunItem $item): ?PlannedEnvironment
    {
        return $run->plan?->environment($item->key);
    }
}
