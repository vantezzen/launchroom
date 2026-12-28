<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Actions\Canvas\AddService;
use App\Actions\Connections\CreateConnection;
use App\Data\Audit\AuditActor;
use App\Data\Canvas\AddServiceData;
use App\Data\Projects\ImportDatabaseData;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\ConnectionMode;
use App\Enums\ConnectionStyle;
use App\Enums\ServiceKind;
use App\Exceptions\DomainRuleViolation;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;

/**
 * A database picked on New project: created in production in its default
 * version and connected to the services that use it.
 */
final readonly class CreateImportedDatabase
{
    public function __construct(
        private AddService $addService,
        private CreateConnection $createConnection,
        private DatabaseEngines $engines,
    ) {}

    /**
     * @param  list<array{service: Service, framework: string|null}>  $consumers
     *
     * @throws DomainRuleViolation on "$field.name"
     */
    public function handle(Project $project, Environment $production, ImportDatabaseData $database, array $consumers, string $field, User $user, AuditActor $actor): Service
    {
        try {
            $service = $this->addService->handle($project, $production, new AddServiceData(
                name: $database->name,
                kind: ServiceKind::Database,
                engine: $database->engine,
                version: $this->engines->for($database->engine)->defaultVersion(),
            ), $user, $actor);
        } catch (DomainRuleViolation $e) {
            throw DomainRuleViolation::on($field.'.name', $e->getMessage());
        }

        foreach ($consumers as $consumer) {
            $style = $consumer['framework'] === 'laravel' ? ConnectionStyle::Laravel : ConnectionStyle::Url;
            $this->createConnection->handle($consumer['service'], $service, ConnectionMode::Private, $style, $user, $actor);
        }

        return $service;
    }
}
