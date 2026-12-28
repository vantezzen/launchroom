<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Variables\CreateVariable;
use App\Data\Audit\AuditActor;
use App\Data\Projects\ImportVariableData;
use App\Data\Variables\VariableInput;
use App\Data\Variables\VariableTargetData;
use App\Enums\VariableExposure;
use App\Enums\VariableType;
use App\Exceptions\DomainRuleViolation;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;

/**
 * The variables typed or pasted on New project, saved for one service in
 * production. Repositories and Docker images share it. Empty values are
 * skipped; a variable a connection also sets wins over the connection
 * (docs/06 §3.1), so the page leaves out what a database should provide.
 */
final readonly class CreateImportedVariables
{
    public function __construct(
        private CreateVariable $createVariable,
    ) {}

    /**
     * @param  list<ImportVariableData>  $variables
     *
     * @throws DomainRuleViolation on $field, naming the key and never the value
     */
    public function handle(Project $project, Environment $production, Service $service, array $variables, string $field, User $user, AuditActor $actor): void
    {
        foreach ($variables as $variable) {
            if ($variable->value === null || $variable->value === '') {
                continue;
            }

            // Browser-inlined keys (NEXT_PUBLIC_*) are never secret (docs/06 §3.3).
            $type = $variable->secret && ! VariableExposure::isBrowserInlined($variable->key) ? VariableType::Secret : VariableType::Config;

            try {
                $this->createVariable->handle($project, $service, new VariableInput(
                    key: $variable->key,
                    value: $variable->value,
                    type: $type,
                    targets: [VariableTargetData::environment($production->public_id)],
                ), $user, $actor);
            } catch (DomainRuleViolation $e) {
                throw DomainRuleViolation::on($field, "{$variable->key}: {$e->getMessage()}");
            }
        }
    }
}
