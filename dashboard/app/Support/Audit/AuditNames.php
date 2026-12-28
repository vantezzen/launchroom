<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Models\Domain;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceInstance;

/**
 * Where an audited change happened, for the entry's `meta` (D177): ids and
 * display names of the project, environment and service, written with the
 * entry so Activity can still name them after they are deleted.
 */
final class AuditNames
{
    /**
     * @return array<string, string>
     */
    public static function project(Project $project): array
    {
        return ['project' => $project->public_id, 'projectName' => $project->name];
    }

    /**
     * @return array<string, string>
     */
    public static function environment(Environment $environment): array
    {
        return [
            ...self::project($environment->project),
            'environment' => $environment->public_id,
            'environmentName' => $environment->name,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function service(Service $service): array
    {
        return [
            ...self::project($service->project),
            'service' => $service->public_id,
            'serviceName' => $service->name,
        ];
    }

    /**
     * A variable's place: its service, or only the project for a shared one.
     *
     * @return array<string, string>
     */
    public static function variable(Project $project, ?Service $service): array
    {
        return $service instanceof Service ? self::service($service) : self::project($project);
    }

    /**
     * @return array<string, string>
     */
    public static function instance(ServiceInstance $instance): array
    {
        return [...self::environment($instance->environment), ...self::service($instance->service)];
    }

    /**
     * @return array<string, string>
     */
    public static function domain(Domain $domain): array
    {
        return self::instance($domain->serviceInstance);
    }
}
