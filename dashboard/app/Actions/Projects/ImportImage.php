<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Canvas\AddService;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Canvas\AddServiceData;
use App\Data\Projects\CreateProjectData;
use App\Data\Projects\ImportImageData;
use App\Enums\AuditAction;
use App\Enums\ServiceKind;
use App\Exceptions\DomainRuleViolation;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Support\Images\ImageReference;
use Illuminate\Support\Facades\DB;

/**
 * "Deploy an image" (New project, U04) in one transaction: the project and
 * its one image service in production, with the port the page detected or
 * the user picked (none: a background process without an address).
 * Deploying is the caller's next step, as with ImportRepository.
 */
final readonly class ImportImage
{
    public function __construct(
        private CreateProject $createProject,
        private AddService $addService,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @throws DomainRuleViolation
     */
    public function handle(Team $team, ImportImageData $data, User $user, AuditActor $actor): Project
    {
        $reference = ImageReference::tryParse(trim($data->image));

        if (! $reference instanceof ImageReference) {
            throw DomainRuleViolation::on('image', 'That isn’t an image name launchroom can read, for example nginx:alpine or ghcr.io/owner/app:1.2.');
        }

        return DB::transaction(function () use ($team, $data, $user, $actor, $reference): Project {
            $project = $this->createProject->handle($team, new CreateProjectData($data->name), $actor);
            $production = $project->production()->sole();

            try {
                $this->addService->handle($project, $production, AddServiceData::from([
                    'name' => $data->serviceName,
                    'kind' => ServiceKind::Image,
                    'image' => trim($data->image),
                    'port' => $data->port,
                ]), $user, $actor);
            } catch (DomainRuleViolation $e) {
                throw DomainRuleViolation::on('serviceName', $e->getMessage());
            }

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ProjectImported,
                actor: $actor,
                teamId: $team->id,
                subjectType: 'project',
                subjectId: $project->public_id,
                meta: [
                    'image' => $reference->canonical(),
                    'port' => $data->port,
                ],
            ));

            return $project;
        });
    }
}
