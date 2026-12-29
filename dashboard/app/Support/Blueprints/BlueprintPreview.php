<?php

declare(strict_types=1);

namespace App\Support\Blueprints;

use App\Data\Blueprints\BlueprintBuild;
use App\Data\Blueprints\BlueprintDatabase;
use App\Data\Blueprints\BlueprintEdgeData;
use App\Data\Blueprints\BlueprintFirewallException;
use App\Data\Blueprints\BlueprintFirewallPreviewData;
use App\Data\Blueprints\BlueprintPreviewData;
use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\BlueprintServicePreviewData;
use App\Data\Blueprints\BlueprintVariable;
use App\Data\Blueprints\BlueprintVariablePreviewData;
use App\Data\Blueprints\ProjectBlueprint;
use App\Data\Blueprints\ServiceChoiceData;
use App\Data\Services\ScalingSettings;
use App\Enums\DatabaseFlavour;
use App\Enums\ServiceKind;
use App\Support\Canvas\ServiceGlyph;
use App\Support\External\ExternalCatalog;
use App\Support\Security\CrsRules;
use App\Support\Variables\GeneratedValues;
use App\Support\Variables\VariableReferences;

/**
 * Turns a blueprint into the picture the import and template flows show
 * before anything exists (docs/17 §4). Variable values never leave: only
 * their keys and whether they are secret, generated or references.
 */
final class BlueprintPreview
{
    /**
     * @param  array<string, ServiceChoiceData>  $choices  by blueprint key
     */
    public static function of(ProjectBlueprint $blueprint, array $choices = []): BlueprintPreviewData
    {
        $defaults = new ScalingSettings;
        $services = [];
        $edges = [];
        $cpus = 0.0;
        $memory = 0;
        $volumes = 0;

        foreach ($blueprint->services as $service) {
            $replicas = $service->scaling->replicas ?? 1;
            // An external service runs elsewhere (D159): nothing here.
            $serviceCpus = $service->kind->runsNothing() ? 0.0 : $service->scaling->cpus ?? $defaults->cpus;
            $serviceMemory = $service->kind->runsNothing() ? 0 : $service->scaling->memoryMb ?? $defaults->memoryMb;
            $serviceVolumes = count($service->volumes) + ($service->kind === ServiceKind::Database ? 1 : 0);
            $cpus += $serviceCpus * $replicas;
            $memory += $serviceMemory * $replicas;
            $volumes += $serviceVolumes;

            $services[] = new BlueprintServicePreviewData(
                key: $service->key,
                name: $service->name,
                kind: $service->kind,
                logo: self::logo($service),
                subtitle: self::subtitle($service, $blueprint),
                group: match (true) {
                    $service->kind === ServiceKind::Database => 'data',
                    $service->public => 'public',
                    default => 'internal',
                },
                port: $service->port,
                public: $service->public,
                replicas: $replicas,
                cpus: $serviceCpus,
                memoryMb: $serviceMemory,
                volumes: $serviceVolumes,
                variables: array_map(static fn (BlueprintVariable $variable): BlueprintVariablePreviewData => new BlueprintVariablePreviewData(
                    $variable->key,
                    $variable->secret,
                    GeneratedValues::contains($variable->value),
                    VariableReferences::parse($variable->value) !== [],
                ), $service->variables),
                notes: $service->notes,
                choice: $choices[$service->key] ?? null,
                privatePorts: $service->privatePorts,
                firewallExceptions: array_map(static fn (BlueprintFirewallException $exception): BlueprintFirewallPreviewData => new BlueprintFirewallPreviewData(
                    $exception->rule,
                    $exception->path,
                    $exception->rule === null ? 'Request content isn’t inspected' : CrsRules::message($exception->rule),
                ), $service->firewallExceptions),
            );

            foreach ($service->connections as $connection) {
                $edges[] = new BlueprintEdgeData($service->key, $connection->to, 'connection');
            }

            if ($service->parent !== null) {
                $edges[] = new BlueprintEdgeData($service->parent, $service->key, 'process');
            }
        }

        return new BlueprintPreviewData($services, $edges, round($cpus, 2), $memory, $volumes, count($blueprint->sharedVariables));
    }

    private static function logo(BlueprintService $service): string
    {
        if ($service->logo !== null && $service->logo !== '') {
            return $service->logo;
        }

        return match ($service->kind) {
            ServiceKind::Database => $service->database->engine->value ?? 'postgres',
            ServiceKind::Image => ServiceGlyph::forImage((string) $service->image),
            ServiceKind::Bucket => 's3',
            ServiceKind::External => ExternalCatalog::find($service->external?->preset)?->logo() ?? 'cloud',
            ServiceKind::Worker => 'worker',
            ServiceKind::Cron => 'cron',
            ServiceKind::App => self::repositoryLogo($service->build?->repository),
        };
    }

    /**
     * The mark of the repository an app builds from: a picker id of the
     * team's GitHub App (`ghr_`) is GitHub, one of its other git connections
     * (`gir_`: plain git, Forgejo, Gitea, GitLab) the generic git mark,
     * never GitHub's. Without one (a template's "your repository") GitHub,
     * where most repositories live.
     */
    private static function repositoryLogo(?string $repository): string
    {
        return $repository !== null && str_starts_with($repository, 'gir_') ? 'git' : 'github';
    }

    private static function subtitle(BlueprintService $service, ProjectBlueprint $blueprint): string
    {
        return match ($service->kind) {
            ServiceKind::Database => $service->database instanceof BlueprintDatabase ? 'Managed '.$service->database->engine->label().' '.$service->database->version.($service->database->flavour instanceof DatabaseFlavour ? ' with '.$service->database->flavour->label() : '') : 'Database',
            ServiceKind::Image => ServiceGlyph::shortImage((string) $service->image),
            ServiceKind::Worker => 'Worker of '.($blueprint->service((string) $service->parent)->name ?? 'an app'),
            ServiceKind::Cron => 'Cron of '.($blueprint->service((string) $service->parent)->name ?? 'an app'),
            ServiceKind::Bucket => count($service->buckets) === 1 ? 'Bucket '.$service->buckets[0]->name : count($service->buckets).' buckets',
            ServiceKind::External => 'At '.(ExternalCatalog::find($service->external?->preset)?->label() ?? 'a provider'),
            ServiceKind::App => ! $service->build instanceof BlueprintBuild || $service->build->context === '' ? 'Built from your repository' : 'Built from ./'.$service->build->context,
        };
    }
}
