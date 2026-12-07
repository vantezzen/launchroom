<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Imports\ImportPlan;
use App\Enums\AuditAction;
use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportRunStatus;
use App\Events\Broadcasts\ImportChanged;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Imports\AdvanceImportRunsJob;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Team;
use App\Models\User;
use App\Queries\Imports\ImportServers;
use App\Services\Imports\ImportPlans;
use App\Services\Imports\ImportVault;
use App\Support\Imports\StartRules;
use Illuminate\Support\Facades\DB;

/**
 * Starts an import (docs/25 §6): the plan is computed once more with the
 * team as it is now and frozen, the values it refers to (the source's,
 * the pasted ones and the ones the planner derived) are sealed, and one
 * item is created per project, persistent environment, logical database,
 * volume and domain. Refused with the reason when no server runs apps or
 * a question that holds back the start is open.
 */
final readonly class StartImportRun
{
    public function __construct(
        private ImportPlans $plans,
        private ImportVault $vault,
        private ImportServers $servers,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ImportRun $run, User $user, AuditActor $actor): ImportRun
    {
        return DB::transaction(function () use ($run, $user, $actor): ImportRun {
            $locked = ImportRun::query()->whereKey($run->id)->with('source')->lockForUpdate()->firstOrFail();

            if ($locked->status !== ImportRunStatus::Planning) {
                throw DomainRuleViolation::conflict($locked->status === ImportRunStatus::Discovering ? 'The source is still being read.' : 'This import has started already.');
            }

            if ($this->servers->for(Team::query()->findOrFail($locked->team_id)) === []) {
                throw DomainRuleViolation::on('start', 'Add a server that runs apps first. Your choices stay as they are.');
            }

            $result = $this->plans->plan($locked, $locked->choices);
            $plan = $result->plan;
            $blocked = StartRules::blocked($plan);

            if ($blocked !== null) {
                throw DomainRuleViolation::on('start', $blocked);
            }

            $this->vault->storeValues($locked, $result->values);
            $locked->plan = $plan;
            $locked->started_by = $user->id;
            $locked->projects_total = count($plan->projects) + count($plan->environments);
            $locked->projects_ready = 0;
            $locked->bytes_expected = $plan->expectedBytes();
            $locked->bytes_copied = 0;
            $locked->advanced_at = now()->toImmutable();
            $locked->transitionTo(ImportRunStatus::Running);
            $this->items($locked, $plan);

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ImportStarted,
                actor: $actor,
                teamId: $locked->team_id,
                subjectType: 'import',
                subjectId: $locked->public_id,
                meta: [
                    'kind' => $locked->source_kind,
                    'projects' => count($plan->projects),
                    'environments' => count($plan->environments),
                    'databases' => count($plan->data),
                    'domains' => count($plan->domains),
                ],
            ));

            ImportChanged::about($locked);
            dispatch(new AdvanceImportRunsJob($locked->id));

            return $locked;
        });
    }

    private function items(ImportRun $run, ImportPlan $plan): void
    {
        $position = 0;
        $create = static function (ImportItemKind $kind, string $key, string $project, array $dependsOn, ?int $bytes = null) use ($run, &$position): void {
            $item = new ImportRunItem([
                'team_id' => $run->team_id,
                'import_run_id' => $run->id,
                'kind' => $kind,
                'key' => $key,
                'project_key' => $project,
                'position' => $position++,
                'depends_on' => array_values($dependsOn),
                'step' => $kind->firstStep(),
                'expected_bytes' => $bytes,
            ]);
            $item->save();
        };

        foreach ($plan->projects as $project) {
            $create(ImportItemKind::Project, $project->key, $project->key, []);

            foreach ($plan->environments as $environment) {
                if ($environment->project === $project->key) {
                    $create(ImportItemKind::Project, $environment->key, $project->key, [$project->key]);
                }
            }

            foreach ($plan->data as $data) {
                if ($data->project === $project->key) {
                    $create(ImportItemKind::Database, $data->key, $project->key, [$data->environment ?? $project->key], $data->expectedBytes);
                }
            }

            foreach ($plan->volumes as $volume) {
                if ($volume->project === $project->key) {
                    $create(ImportItemKind::Volume, $volume->key, $project->key, [$project->key], $volume->expectedBytes);
                }
            }

            foreach ($plan->buckets as $bucket) {
                if ($bucket->project === $project->key) {
                    $create(ImportItemKind::Bucket, $bucket->key, $project->key, array_values(array_filter([$project->key, $bucket->dataItem])), $bucket->expectedBytes);
                }
            }

            foreach ($plan->domains as $domain) {
                if ($domain->project === $project->key) {
                    $create(ImportItemKind::Domain, $domain->key, $project->key, [$project->key]);
                }
            }
        }
    }
}
