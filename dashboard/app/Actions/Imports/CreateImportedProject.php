<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Blueprints\ApplyBlueprint;
use App\Actions\Projects\CreateProject;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\ProjectBlueprint;
use App\Data\Imports\ImportItemState;
use App\Data\Imports\PlannedBucketItem;
use App\Data\Imports\PlannedProject;
use App\Data\Projects\CreateProjectData;
use App\Enums\AuditAction;
use App\Enums\Buckets\StorageProvider;
use App\Exceptions\DomainRuleViolation;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Services\Buckets\BucketBackings;
use App\Services\Imports\ImportVault;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\PlanMaterializer;
use App\Support\Imports\SealedValues;
use Illuminate\Support\Facades\DB;

/**
 * The create step of a project item (docs/25 §6.2): the planned blueprint
 * gets its values back (PlanMaterializer, never stored) and is applied to
 * a new project's production environment without deploying. Domains are
 * left out here: the run's domain items add them one by one, so a domain
 * taken in the meantime becomes a question instead of failing the
 * project. One savepoint: a refusal leaves nothing half made.
 */
final readonly class CreateImportedProject
{
    public function __construct(
        private CreateProject $createProject,
        private ApplyBlueprint $apply,
        private ImportVault $vault,
        private RecordAuditEvent $audit,
        private BucketBackings $backings,
    ) {}

    /**
     * @throws DomainRuleViolation
     */
    public function handle(ImportRun $run, ImportRunItem $item, PlannedProject $planned, User $user): void
    {
        $actor = AuditActor::user($user);
        $team = Team::query()->findOrFail($run->team_id);
        $values = $this->vault->values($run);
        $blueprint = $this->withoutDomains(PlanMaterializer::blueprint($planned, $values));

        DB::transaction(function () use ($run, $item, $planned, $user, $actor, $team, $blueprint, $values): void {
            $project = $this->createProject->handle($team, new CreateProjectData(mb_substr($planned->name, 0, 100)), $actor);
            $production = $project->production()->sole();
            $services = $this->apply->handle($project, $production, $blueprint, null, null, $user, $actor);
            $this->keepAtProvider($run, $planned, $services, $production->id, $values, $user);

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ProjectImported,
                actor: $actor,
                teamId: $team->id,
                subjectType: 'project',
                subjectId: $project->public_id,
                meta: [
                    'source' => 'import',
                    'platform' => $run->source_kind,
                    'import' => $run->public_id,
                    'services' => array_map(static fn (BlueprintService $service): string => $service->kind->value, $blueprint->services),
                ],
            ));

            $item->project_id = $project->id;
            $item->state = new ImportItemState(
                services: array_map(static fn (Service $service): int => $service->id, $services),
                environmentId: $production->id,
            );
            $item->save();
        });
    }

    private function withoutDomains(ProjectBlueprint $blueprint): ProjectBlueprint
    {
        return new ProjectBlueprint(
            name: $blueprint->name,
            services: array_map(static function (BlueprintService $service): BlueprintService {
                $copy = clone $service;
                $copy->domain = null;
                $copy->domains = [];

                return $copy;
            }, $blueprint->services),
            sharedVariables: $blueprint->sharedVariables,
            version: $blueprint->version,
        );
    }

    /**
     * Buckets whose files stay at the provider (D150): production's Bucket
     * service uses them from there before its first deploy, with the
     * source's keys (or the ones pasted for the bucket_keys question).
     * Previews get their own bucket on the server.
     *
     * @param  array<string, Service>  $services  blueprint key => created service
     */
    private function keepAtProvider(ImportRun $run, PlannedProject $planned, array $services, int $environmentId, SealedValues $values, User $user): void
    {
        $byService = [];

        foreach ($run->plan->buckets ?? [] as $bucket) {
            $endpoint = ImportPlanner::providerEndpoint($bucket->from);

            if (! $bucket->atProvider || $bucket->project !== $planned->key || $endpoint === null || ! isset($services[$bucket->service])) {
                continue;
            }

            [$access, $secret] = $this->keys($run, $bucket, $values);
            $byService[$bucket->service] ??= ['endpoint' => $endpoint, 'bucket' => $bucket, 'access' => $access, 'secret' => $secret, 'buckets' => []];
            $byService[$bucket->service]['buckets'][$bucket->targetBucket] = (string) $bucket->from->bucket;
        }

        foreach ($byService as $key => $found) {
            $instance = ServiceInstance::query()->where('service_id', $services[$key]->id)->where('environment_id', $environmentId)->sole();
            $from = $found['bucket']->from;

            // One provider per Bucket service: buckets of other providers are copied.
            $this->backings->adopt(
                $instance,
                StorageProvider::fromEndpoint($found['endpoint']),
                $found['endpoint'],
                $from->region ?? 'us-east-1',
                $from->pathStyle || StorageProvider::fromEndpoint($found['endpoint'])->pathStyleByDefault(),
                $found['buckets'],
                $found['access'],
                $found['secret'],
                $user,
            );
        }
    }

    /**
     * @return array{string, string}
     *
     * @throws DomainRuleViolation when the keys are missing
     */
    private function keys(ImportRun $run, PlannedBucketItem $bucket, SealedValues $values): array
    {
        $access = $values->reveal($bucket->from->accessKey);
        $secret = $values->reveal($bucket->from->secretKey);
        $answer = $bucket->question === null ? null : $run->plan?->question($bucket->question)?->answer;

        if ($answer?->valueRef !== null) {
            /** @var array{id?: mixed, secret?: mixed} $pasted */
            $pasted = json_decode((string) $values->reveal($answer->valueRef), true) ?: [];
            $access = is_string($pasted['id'] ?? null) ? $pasted['id'] : null;
            $secret = is_string($pasted['secret'] ?? null) ? $pasted['secret'] : null;
        }

        if ($access === null || $secret === null || $access === '' || $secret === '') {
            throw DomainRuleViolation::on('keys', "The keys for {$bucket->name} are missing. Paste them again.");
        }

        return [$access, $secret];
    }
}
