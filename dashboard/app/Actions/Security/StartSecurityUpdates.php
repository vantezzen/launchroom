<?php

declare(strict_types=1);

namespace App\Actions\Security;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Deployments\DeploymentCommit;
use App\Data\Protocol\V1\SecurityPatch;
use App\Data\Security\SecurityPatchCandidate;
use App\Enums\AuditAction;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\EnvironmentKind;
use App\Enums\Security\AutoFixState;
use App\Enums\Security\InventoryStatus;
use App\Enums\Security\SecurityFindingStatus;
use App\Enums\Security\SecurityPatchStatus;
use App\Events\CanvasChanged;
use App\Exceptions\UnresolvedReferences;
use App\Jobs\Security\EvaluateSecurityFindingsJob;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Security\ImageInventory;
use App\Models\Security\SecurityFinding;
use App\Models\Security\SecurityPatch as SecurityPatchRecord;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Queries\Security\SecurityPatchList;
use App\Services\Builds\BuildRouting;
use App\Services\Deployments\DeploymentFactory;
use App\Services\Variables\SpecVariableResolver;
use App\Support\Security\PatchRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Security updates by launchroom (D140, docs/04 §15), every minute
 * (`launchroom:security:updates`):
 *
 * 1. closes the patch rows of deployments whose outcome is known
 *    ({@see FinishSecurityPatches}; a deployment in probation waits);
 * 2. starts a pending patch row for every open production finding an
 *    automatic fix covers and nothing attempts yet, so the security
 *    center says "Fixing automatically" within a minute; a package whose
 *    last attempt failed gets a new attempt only when a newer fixed
 *    version appeared or one of the user's deployments went live since;
 * 3. rebuilds the live version of each app with waiting rows: the live
 *    deployment's revision and commit (staged changes stay staged), with
 *    the app's workers and crons, trigger `security_update`, through the
 *    normal state machine (probation and automatic rollback included). At
 *    most one an hour per app, never while a deployment of the app or its
 *    processes is unfinished, never for previews or other environments,
 *    at most MAX_RUNNING_PER_TEAM of a team at once, only into free build
 *    slots and never while a build of the user waits ({@see capacity()};
 *    LeaseTasks leases their builds last). Waiting apps go oldest first.
 *
 * Rows that wait for a rebuild are taken over by any deployment of the app
 * in between (DeploymentFactory sends the same patches).
 */
final readonly class StartSecurityUpdates
{
    /** At most one automatic security rebuild per app in this many minutes. */
    public const int BATCH_MINUTES = 60;

    /**
     * At most this many automatic security rebuilds (apps) of a team run at
     * once, and never more than its build servers have free slots: the
     * first sweep after an update may find many apps to fix, and their
     * builds must not take the build slots from the team's own deploys.
     * The others wait for a later sweep (their rows are pending already).
     */
    public const int MAX_RUNNING_PER_TEAM = 2;

    public function __construct(
        private FinishSecurityPatches $finish,
        private SecurityPatchList $patches,
        private DeploymentFactory $factory,
        private SpecVariableResolver $resolver,
        private RecordAuditEvent $audit,
        private BuildRouting $routing,
    ) {}

    /**
     * @return array{finished: int, started: int, deployments: int}
     */
    public function handle(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $finished = $this->finishKnownOutcomes($now);
        $apps = $this->startRows($now);
        $deployments = 0;
        /** @var array<int, int> $budget rebuilds each team may still start in this sweep */
        $budget = [];

        // Oldest waiting first, so a backlog drains in order.
        foreach ($apps as $appId) {
            $app = ServiceInstance::query()->with(['service', 'environment.project'])->find($appId);

            if (! $app instanceof ServiceInstance || ! $this->due($app, $now)) {
                continue;
            }

            $budget[$app->team_id] ??= $this->capacity($app->team_id);

            if ($budget[$app->team_id] <= 0) {
                continue;
            }

            $started = $this->rebuild($app);

            if ($started > 0) {
                $deployments += $started;
                $budget[$app->team_id]--;
            }
        }

        return ['finished' => $finished, 'started' => count($apps), 'deployments' => $deployments];
    }

    private function finishKnownOutcomes(CarbonImmutable $now): int
    {
        $count = 0;
        /** @var list<int> $ids */
        $ids = SecurityPatchRecord::query()->where('status', SecurityPatchStatus::Pending->value)->whereNotNull('deployment_id')->distinct()->pluck('deployment_id')->all();

        foreach (Deployment::query()->whereKey($ids)->get() as $deployment) {
            if ($deployment->status->isFinished()) {
                $count += $this->finish->handle($deployment, $now);
            }
        }

        return $count;
    }

    /**
     * Pending rows for what needs an attempt; returns the apps that have
     * rows waiting for a rebuild.
     *
     * @return list<int>
     */
    private function startRows(CarbonImmutable $now): array
    {
        $findings = SecurityFinding::query()
            ->where('status', SecurityFindingStatus::Open->value)
            ->whereIn('auto_fix', [AutoFixState::Expected->value, AutoFixState::Failed->value])
            ->whereNotNull('fixed_version')
            ->whereIn('environment_id', Environment::query()->select('id')->where('kind', EnvironmentKind::Production->value))
            ->whereIn('service_instance_id', ServiceInstance::query()->select('id')->where('security_updates', true)
                // Findings of the image before stay open until the live one is
                // scanned, which may have the fix already.
                ->whereColumn('service_instances.active_deployment_id', 'security_findings.deployment_id'))
            ->lazyById(500);

        $created = [];

        foreach ($findings as $finding) {
            $patch = PatchRules::patch($finding->ecosystem, $finding->name, $finding->version, (string) $finding->fixed_version);

            if (! $patch instanceof SecurityPatch) {
                continue;
            }

            $last = SecurityPatchRecord::query()
                ->where('service_instance_id', $finding->service_instance_id)
                ->where('ecosystem', $finding->ecosystem)
                ->where('name', $finding->name)
                ->where('from_version', $finding->version)
                ->latest('id')
                ->first();

            $start = match (true) {
                ! $last instanceof SecurityPatchRecord => $finding->auto_fix === AutoFixState::Expected,
                $last->status === SecurityPatchStatus::Failed => $this->retry($finding, $last),
                default => false,
            };

            if (! $start) {
                continue;
            }

            $instance = $finding->serviceInstance()->with(['service', 'environment'])->first();
            $app = $instance instanceof ServiceInstance ? SecurityPatchList::appOf($instance) : null;

            if (! $app instanceof ServiceInstance || ! $app->security_updates) {
                continue;
            }

            SecurityPatchRecord::query()->create([
                'team_id' => $finding->team_id,
                'project_id' => $finding->project_id,
                'environment_id' => $finding->environment_id,
                'service_instance_id' => $finding->service_instance_id,
                'ecosystem' => $finding->ecosystem,
                'name' => $finding->name,
                'from_version' => $finding->version,
                'to_version' => $patch->fixed,
                'started_at' => $now,
            ]);
            $created[$finding->team_id] = true;
        }

        foreach (array_keys($created) as $teamId) {
            dispatch(new EvaluateSecurityFindingsJob($teamId));
        }

        // A waiting row whose finding went away (the lockfile was updated meanwhile) never started: drop it.
        SecurityPatchRecord::query()
            ->where('status', SecurityPatchStatus::Pending->value)
            ->whereNull('deployment_id')
            ->whereNotExists(static fn (QueryBuilder $query) => $query->selectRaw('1')->from('security_findings')
                ->whereColumn('security_findings.service_instance_id', 'security_patches.service_instance_id')
                ->whereColumn('security_findings.ecosystem', 'security_patches.ecosystem')
                ->whereColumn('security_findings.name', 'security_patches.name')
                ->whereColumn('security_findings.version', 'security_patches.from_version')
                ->where('security_findings.status', SecurityFindingStatus::Open->value))
            ->delete();

        $apps = [];

        foreach (SecurityPatchRecord::query()->where('status', SecurityPatchStatus::Pending->value)->whereNull('deployment_id')->with('serviceInstance.service')->lazyById(500) as $row) {
            $app = SecurityPatchList::appOf($row->serviceInstance);

            if ($app instanceof ServiceInstance) {
                $apps[$app->id] = $app->id;
            }
        }

        return array_values($apps);
    }

    /**
     * A failed attempt gets one more when a newer fixed version appeared,
     * or when a deployment of the user went live after it (the user's
     * deploys don't carry a patch that failed, so a broken update never
     * blocks them).
     */
    private function retry(SecurityFinding $finding, SecurityPatchRecord $last): bool
    {
        if (PatchRules::compare((string) $finding->fixed_version, $last->to_version) > 0) {
            return true;
        }

        $instance = $finding->serviceInstance()->with('service')->first();
        $app = $instance instanceof ServiceInstance ? SecurityPatchList::appOf($instance) : null;

        return $app instanceof ServiceInstance && $last->finished_at !== null && Deployment::query()
            ->where('service_instance_id', $app->id)
            ->where('trigger', '!=', DeploymentTrigger::SecurityUpdate->value)
            ->whereNotIn('trigger', [DeploymentTrigger::Rollback->value, DeploymentTrigger::Restart->value, DeploymentTrigger::Start->value])
            ->where('went_live_at', '>', $last->finished_at)
            ->exists();
    }

    private function due(ServiceInstance $app, CarbonImmutable $now): bool
    {
        if (! $app->security_updates || $app->environment->kind !== EnvironmentKind::Production || $app->active_deployment_id === null || $app->stopped_at !== null) {
            return false;
        }

        // The live image may have the fix already: its scan comes first.
        $scanned = Deployment::query()
            ->whereKey($app->active_deployment_id)
            ->whereIn('inventory_id', ImageInventory::query()->select('id')->where('status', InventoryStatus::Ready->value))
            ->exists();

        if (! $scanned) {
            return false;
        }

        $family = $this->family($app);
        $busy = Deployment::query()
            ->whereIn('service_instance_id', $family)
            ->whereIn('status', DeploymentStatus::values(DeploymentStatus::unfinished()))
            ->exists();

        if ($busy) {
            return false;
        }

        $recent = Deployment::query()
            ->where('service_instance_id', $app->id)
            ->where('trigger', DeploymentTrigger::SecurityUpdate->value)
            ->where('created_at', '>', $now->subMinutes(self::BATCH_MINUTES))
            ->exists();

        return ! $recent;
    }

    /**
     * How many security rebuilds the team may start now: none while a
     * build of the user waits for a slot (user deploys go first), else at
     * most MAX_RUNNING_PER_TEAM apps at once and never more than the team's
     * build servers have free slots (launchroomd queues builds per slot, so
     * a rebuild started into a full server would hold up the next deploy).
     * LeaseTasks holds their build tasks back the same way.
     */
    private function capacity(int $teamId): int
    {
        $waiting = DaemonTask::query()
            ->where('team_id', $teamId)
            ->where('status', DaemonTaskStatus::Pending->value)
            ->where('type', DaemonTaskType::Build->value);

        $userWaiting = (clone $waiting)
            ->where(static fn (EloquentBuilder $q) => $q->whereNull('deployment_id')->orWhereNotIn('deployment_id', Deployment::query()->select('id')->where('trigger', DeploymentTrigger::SecurityUpdate->value)))
            ->exists();

        if ($userWaiting) {
            return 0;
        }

        $running = Deployment::query()
            ->where('team_id', $teamId)
            ->where('trigger', DeploymentTrigger::SecurityUpdate->value)
            ->whereIn('status', DeploymentStatus::values(DeploymentStatus::unfinished()))
            ->whereIn('service_instance_id', ServiceInstance::query()->select('id')->whereIn('service_id', Service::query()->select('id')->whereNull('parent_service_id')))
            ->distinct()
            ->count('service_instance_id');

        $free = 0;

        foreach ($this->routing->builders($teamId) as $builder) {
            if ($builder->online) {
                $free += max(0, max(1, $builder->slots) - $builder->running);
            }
        }

        return max(0, min(self::MAX_RUNNING_PER_TEAM - $running, $free - $waiting->count()));
    }

    /**
     * The app and its workers and crons in its environment.
     *
     * @return list<int>
     */
    private function family(ServiceInstance $app): array
    {
        /** @var list<int> $children */
        $children = ServiceInstance::query()
            ->where('environment_id', $app->environment_id)
            ->whereIn('service_id', Service::query()->select('id')->where('parent_service_id', $app->service_id))
            ->pluck('id')
            ->all();

        return [$app->id, ...$children];
    }

    /**
     * Rebuilds the live version of $app and its processes with the patches.
     */
    private function rebuild(ServiceInstance $app): int
    {
        return DB::transaction(function () use ($app): int {
            $app = ServiceInstance::query()->whereKey($app->id)->with(['service', 'environment.project', 'activeDeployment.revision'])->lockForUpdate()->firstOrFail();
            $live = $app->activeDeployment;
            $revision = $live?->revision;

            if ($live === null || $revision === null) {
                return 0;
            }

            $candidates = array_values(array_filter($this->patches->for($app), static fn (SecurityPatchCandidate $candidate): bool => $candidate->instanceIds !== []));

            if ($candidates === []) {
                return 0;
            }

            $spec = $revision->spec;
            $service = $spec->service($app->service->public_id);
            $project = $app->environment->project;

            if ($service === null || ! $service->enabled) {
                return 0;
            }

            try {
                $env = $this->resolver->resolve($project, $spec, $service);
            } catch (UnresolvedReferences) {
                return 0;
            }

            // The versions the build installs are known only after it ran: the title names the packages.
            $names = array_values(array_unique(array_map(static fn (SecurityPatchCandidate $candidate): string => $candidate->patch->name, $candidates)));
            $title = 'Security update: '.match (true) {
                count($names) === 1 => $names[0],
                count($names) <= 3 => implode(', ', array_slice($names, 0, -1)).' and '.end($names),
                default => implode(', ', array_slice($names, 0, 2)).' and '.(count($names) - 2).' more',
            };

            $deployment = $this->factory->create($project, $app, $revision, $spec, $service, $env, DeploymentTrigger::SecurityUpdate, null, DeploymentCommit::of($live), title: mb_substr($title, 0, 200));
            $count = 1;

            // Workers and crons run the app's image: they take the patched build.
            foreach (ServiceInstance::query()->whereKey(array_slice($this->family($app), 1))->with(['service', 'activeDeployment'])->get() as $child) {
                $childService = $spec->service($child->service->public_id);

                if ($childService === null || ! $childService->enabled || $child->active_deployment_id === null || $child->stopped_at !== null) {
                    continue;
                }

                try {
                    $childEnv = $this->resolver->resolve($project, $spec, $childService);
                } catch (UnresolvedReferences) {
                    continue;
                }

                $this->factory->create($project, $child, $revision, $spec, $childService, $childEnv, DeploymentTrigger::SecurityUpdate, null, DeploymentCommit::of($child->activeDeployment ?? $live), title: mb_substr($title, 0, 200));
                $count++;
            }

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DeploymentRedeployed,
                actor: AuditActor::system(),
                teamId: $app->team_id,
                subjectType: 'deployment',
                subjectId: $deployment->public_id,
                meta: [
                    'service' => $app->service->public_id,
                    'from' => $live->public_id,
                    'revision' => $revision->number,
                    'securityUpdate' => true,
                    'patches' => array_map(static fn (SecurityPatchCandidate $candidate): string => $candidate->patch->name.'@'.$candidate->patch->fixed, array_slice($candidates, 0, 20)),
                ],
            ));
            CanvasChanged::forInstance($app);

            return $count;
        });
    }
}
