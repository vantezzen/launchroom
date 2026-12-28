<?php

declare(strict_types=1);

namespace App\Services\External;

use App\Data\Services\ExternalSource;
use App\Data\Variables\VariableTargetRow;
use App\Enums\EnvironmentKind;
use App\Enums\External\ExternalPreviewValues;
use App\Enums\ServiceKind;
use App\Enums\VariableType;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Variable;
use App\Models\VariableTarget;
use App\Services\Variables\ProductionSecretPolicy;
use App\Services\Variables\VariableStore;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use SensitiveParameter;

/**
 * Where an external service's values live (D159): ordinary variables of
 * the service, one set per environment (secrets sealed like every
 * secret), and for previews a set targeted at all previews, copied from
 * staging or production by the service's previews setting. Connections
 * reference these rows, so nothing else needs to know about them.
 * Callers own authorization; writes run inside VariableStore::write.
 */
final readonly class ExternalValues
{
    public function __construct(
        private VariableStore $variables,
        private ProductionSecretPolicy $policy,
    ) {}

    /**
     * Replaces the service's values in the instance's environment (staged:
     * apps get them with their next deploy).
     *
     * @param  array<string, array{string, VariableType}>  $rows  key => value and type
     */
    public function write(ServiceInstance $instance, #[SensitiveParameter] array $rows, ?User $actor = null): void
    {
        $instance->loadMissing('environment.project', 'service');
        $environment = $instance->environment;
        $project = $environment->project;
        $service = $instance->service;

        $this->variables->write($project, function () use ($project, $service, $environment, $rows, $actor): void {
            $this->clear($service, $environment->id);

            foreach ($rows as $key => [$value, $type]) {
                $this->variables->create($project, $service, $key, $value, $type, [VariableTargetRow::environment($environment->id)], actor: $actor);
            }

            if ($environment->kind !== EnvironmentKind::Preview) {
                $this->syncPreviews($service, $actor);
            }
        });
    }

    /**
     * The service's values in the instance's environment, key => plaintext:
     * rows targeted at it, and in a preview the rows for all previews. In
     * memory only; callers never serialize them.
     *
     * @return array<string, string>
     */
    public function current(ServiceInstance $instance): array
    {
        $instance->loadMissing('environment.project');

        return array_map(fn (Variable $row): string => $this->variables->plaintext($instance->environment->project, $row), $this->stored($instance));
    }

    /**
     * The rows behind {@see current()}.
     *
     * @return array<string, Variable>
     */
    public function stored(ServiceInstance $instance): array
    {
        $instance->loadMissing('environment', 'service');
        $rows = [];

        foreach ($this->rows($instance->service, $instance->environment) as $row) {
            $rows[$row->key] = $row;
        }

        return $rows;
    }

    /**
     * Which external instances have values in their environment, one query
     * for all of them (node statuses).
     *
     * @param  Collection<int, ServiceInstance>  $instances
     * @return array<int, bool> instance id => configured
     */
    public static function configured(Collection $instances): array
    {
        $external = $instances->filter(static fn (ServiceInstance $instance): bool => $instance->service->kind === ServiceKind::External);

        if ($external->isEmpty()) {
            return [];
        }

        $targets = VariableTarget::query()
            ->join('variables', 'variables.id', '=', 'variable_targets.variable_id')
            ->whereIn('variables.service_id', $external->pluck('service_id')->unique()->values()->all())
            ->whereNull('variables.connection_id')
            ->get(['variables.service_id', 'variable_targets.environment_id', 'variable_targets.all_previews']);

        $previews = Environment::query()
            ->whereIn('id', $external->pluck('environment_id')->unique()->values()->all())
            ->where('kind', EnvironmentKind::Preview->value)
            ->pluck('id')
            ->all();
        $out = [];

        foreach ($external as $instance) {
            $preview = in_array($instance->environment_id, $previews, true);
            $out[$instance->id] = $targets->contains(static fn (VariableTarget $target): bool => $target->getAttribute('service_id') == $instance->service_id
                && ($target->environment_id === $instance->environment_id || ($preview && $target->all_previews)));
        }

        return $out;
    }

    /**
     * Rewrites the values previews get (D159): staging's (the oldest
     * lasting environment besides production that has values), or
     * production's when the service opted in and the project allows it,
     * or none. Under "production secrets must differ from preview" a
     * staging secret equal to production's keeps previews without values.
     */
    public function syncPreviews(Service $service, ?User $actor = null): void
    {
        $source = $service->source;

        if (! $source instanceof ExternalSource) {
            return;
        }

        $service->loadMissing('project');
        $project = $service->project;

        $this->variables->write($project, function () use ($service, $source, $project, $actor): void {
            $this->clear($service, null);
            $from = $this->previewSource($service, $source, $project);

            if (! $from instanceof Environment) {
                return;
            }

            $rows = $this->rows($service, $from);
            $macs = $from->kind === EnvironmentKind::Production ? [] : $this->policy->productionSecretMacs($project);

            if ($macs !== [] && $rows->contains(fn (Variable $row): bool => $row->type === VariableType::Secret && $this->policy->equalsProduction($project, $row, $macs))) {
                return;
            }

            foreach ($rows as $row) {
                $this->variables->create($project, $service, $row->key, $this->variables->plaintext($project, $row), $row->type, [VariableTargetRow::previews()], actor: $actor);
            }
        });
    }

    /** The environment previews copy from; null: they get no values. */
    public function previewSource(Service $service, ExternalSource $source, Project $project): ?Environment
    {
        if ($source->previews === ExternalPreviewValues::None) {
            return null;
        }

        if ($source->previews === ExternalPreviewValues::Production) {
            return $this->policy->enabled($project) ? null : $project->environments()->where('kind', EnvironmentKind::Production->value)->first();
        }

        foreach ($project->environments()->where('kind', EnvironmentKind::Persistent->value)->orderBy('id')->get() as $environment) {
            if ($this->rows($service, $environment)->isNotEmpty()) {
                return $environment;
            }
        }

        return null;
    }

    /**
     * @return Collection<int, Variable>
     */
    private function rows(Service $service, Environment $environment): Collection
    {
        $preview = $environment->kind === EnvironmentKind::Preview;

        return Variable::query()
            ->where('project_id', $service->project_id)
            ->where('service_id', $service->id)
            ->whereNull('connection_id')
            ->whereHas('targets', static fn (Builder $query) => $query->where(static function (Builder $query) use ($environment, $preview): void {
                $query->where('environment_id', $environment->id);

                if ($preview) {
                    $query->orWhere(static fn (Builder $query) => $query->where('all_previews', true)->whereNull('branch_pattern'));
                }
            }))
            ->orderBy('id')
            ->get();
    }

    /**
     * Removes the target from every row of the service that has it; a row
     * left without targets goes.
     */
    private function clear(Service $service, ?int $environmentId): void
    {
        $rows = Variable::query()
            ->where('project_id', $service->project_id)
            ->where('service_id', $service->id)
            ->whereNull('connection_id')
            ->whereHas('targets', static fn (Builder $query) => $environmentId !== null
                ? $query->where('environment_id', $environmentId)
                : $query->where('all_previews', true)->whereNull('branch_pattern'))
            ->lockForUpdate()
            ->get();

        foreach ($rows as $row) {
            $this->variables->touch($row->key);
            $environmentId !== null
                ? $row->targets()->where('environment_id', $environmentId)->delete()
                : $row->targets()->where('all_previews', true)->whereNull('branch_pattern')->delete();

            if (! $row->targets()->exists()) {
                $row->delete();
            }
        }
    }
}
