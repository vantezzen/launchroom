<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Environments\CreateEnvironment;
use App\Actions\Variables\ImportVariables;
use App\Data\Audit\AuditActor;
use App\Data\Environments\CreateEnvironmentData;
use App\Data\Imports\ImportItemState;
use App\Data\Imports\PlannedEnvironment;
use App\Data\Imports\PlannedLiteral;
use App\Data\Variables\VariableTargetData;
use App\Exceptions\DomainRuleViolation;
use App\Models\Environment;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;
use App\Services\Imports\ImportVault;
use App\Support\Slug;
use App\Support\Variables\EnvFileWriter;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The create step of a persistent environment item (docs/25 §3.5): the
 * environment is created from the imported project's production
 * (settings, fresh database credentials, empty volumes, variables with
 * fresh generated values) and then gets the values that differ at the
 * source, targeted at it. References stay environment-relative, so its
 * apps reach its own databases. One savepoint.
 */
final readonly class CreateImportedEnvironment
{
    public function __construct(
        private CreateEnvironment $createEnvironment,
        private ImportVariables $variables,
        private ImportVault $vault,
    ) {}

    /**
     * @throws DomainRuleViolation
     */
    public function handle(ImportRun $run, ImportRunItem $item, PlannedEnvironment $planned, ImportRunItem $production, User $user): void
    {
        $project = Project::query()->findOrFail($production->project_id ?? throw new LogicException('The project isn’t created yet.'));
        $actor = AuditActor::user($user);
        $values = $this->vault->values($run);

        DB::transaction(function () use ($item, $planned, $production, $project, $user, $actor, $values): void {
            $environment = $this->existing($project, $planned->name)
                ?? $this->createEnvironment->handle($project, new CreateEnvironmentData($planned->name), $user, $actor);
            $byService = [];

            foreach ($planned->literals as $literal) {
                if ($literal->kind === PlannedLiteral::VARIABLE) {
                    $byService[$literal->service ?? ''][] = $literal;
                }
            }

            foreach ($byService as $key => $literals) {
                $serviceId = $key === '' ? null : ($production->state->services[$key] ?? null);

                if ($key !== '' && $serviceId === null) {
                    continue;
                }

                $content = implode('', array_map(static fn (PlannedLiteral $literal): string => EnvFileWriter::line(
                    $literal->name,
                    $values->reveal($literal->valueRef) ?? throw new LogicException("The value of {$literal->name} is missing."),
                ), $literals));

                $this->variables->handle(
                    $project,
                    $serviceId === null ? null : Service::query()->findOrFail($serviceId),
                    $content,
                    [VariableTargetData::environment($environment->public_id)],
                    $user,
                    $actor,
                );
            }

            $item->project_id = $project->id;
            $item->state = new ImportItemState(services: $production->state->services, environmentId: $environment->id);
            $item->save();
        });
    }

    /** A retry after the environment was created finds it again. */
    private function existing(Project $project, string $name): ?Environment
    {
        return $project->environments()->where('slug', Slug::from($name, 'environment'))->first();
    }
}
