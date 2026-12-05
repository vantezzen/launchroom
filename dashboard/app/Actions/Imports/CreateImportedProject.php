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
use App\Data\Imports\PlannedProject;
use App\Data\Projects\CreateProjectData;
use App\Enums\AuditAction;
use App\Exceptions\DomainRuleViolation;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Services\Imports\ImportVault;
use App\Support\Imports\PlanMaterializer;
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
    ) {}

    /**
     * @throws DomainRuleViolation
     */
    public function handle(ImportRun $run, ImportRunItem $item, PlannedProject $planned, User $user): void
    {
        $actor = AuditActor::user($user);
        $team = Team::query()->findOrFail($run->team_id);
        $blueprint = $this->withoutDomains(PlanMaterializer::blueprint($planned, $this->vault->values($run)));

        DB::transaction(function () use ($run, $item, $planned, $user, $actor, $team, $blueprint): void {
            $project = $this->createProject->handle($team, new CreateProjectData(mb_substr($planned->name, 0, 100)), $actor);
            $production = $project->production()->sole();
            $services = $this->apply->handle($project, $production, $blueprint, null, null, $user, $actor);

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
}
