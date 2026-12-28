<?php

declare(strict_types=1);

namespace App\Support\Ingress;

use App\Enums\EnvironmentKind;
use App\Models\Domain;

/**
 * Why a hostname can't be added again. Hostnames are unique across the
 * install, so the service that has it is named only when it belongs to the
 * same team; another team's is never told apart from any other conflict.
 */
final class TakenHostname
{
    /**
     * @param  list<string>  $hostnames
     */
    public static function message(int $teamId, array $hostnames, string $otherwise): string
    {
        $domain = Domain::query()
            ->where('team_id', $teamId)
            ->whereIn('hostname', $hostnames)
            ->with(['serviceInstance.service.project', 'serviceInstance.environment'])
            ->first();

        if (! $domain instanceof Domain) {
            return $otherwise;
        }

        $service = $domain->serviceInstance->service;
        $environment = $domain->serviceInstance->environment;
        $place = $environment->kind === EnvironmentKind::Production ? $service->project->name : "{$service->project->name}, {$environment->name}";

        return "{$domain->hostname} is already used by {$service->name} ({$place}). Remove it there first.";
    }
}
