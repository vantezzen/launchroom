<?php

declare(strict_types=1);

namespace App\Queries\External;

use App\Data\External\ExternalSuggestionData;
use App\Data\External\ExternalSuggestionServiceData;
use App\Enums\EnvironmentKind;
use App\Enums\External\ExternalPresetKind;
use App\Enums\ServiceKind;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Variable;
use App\Models\VariableTarget;
use App\Services\Variables\VariableStore;
use App\Support\Canvas\ServiceGlyph;
use App\Support\External\ExternalMatch;
use App\Support\External\ExternalMatcher;
use App\Support\External\ExternalPresetDefinition;
use Illuminate\Support\Collection;

/**
 * Outside services hiding in a project's variables (D162): the matcher
 * over each app's own literal variables in each lasting environment,
 * grouped per provider across services and environments. A provider whose
 * services hold different values in one environment (two Stripe accounts)
 * becomes one suggestion per service. Dismissed suggestions and those
 * complete in no environment are left out.
 *
 * Values are decrypted in memory to match prefixes and hosts and never
 * leave this class except as ExternalSuggestion for the move. Callers own
 * authorization (`manageExternal`-like: projects.manage + variables.write).
 */
final readonly class ExternalSuggestions
{
    /** The kinds whose own variables an app reads. */
    private const array CONSUMERS = [ServiceKind::App, ServiceKind::Image, ServiceKind::Worker, ServiceKind::Cron];

    public function __construct(
        private VariableStore $variables,
    ) {}

    /**
     * @return list<ExternalSuggestionData>
     */
    public function data(Project $project): array
    {
        return array_map(function (ExternalSuggestion $suggestion): ExternalSuggestionData {
            $preset = $suggestion->preset;
            $incomplete = [];

            foreach ($suggestion->environments as $entry) {
                if ($entry['missing'] !== []) {
                    $labels = array_map(static fn (string $key): string => $preset->variable($key)->label ?? ($key === 'MAIL_FROM_ADDRESS' ? 'From address' : $key), $entry['missing']);
                    $incomplete[] = $entry['environment']->name.' ('.implode(', ', $labels).')';
                }
            }

            return new ExternalSuggestionData(
                id: $suggestion->id,
                preset: $preset->id,
                label: $preset->label(),
                logo: $preset->logo(),
                category: $preset->categoryLabel(),
                serviceName: $preset->defaultName(),
                services: array_map(static fn (Service $service): ExternalSuggestionServiceData => new ExternalSuggestionServiceData(
                    $service->public_id,
                    $service->name,
                    ServiceGlyph::logo($service),
                    $suggestion->keysOf($service),
                ), $suggestion->services),
                environments: array_map(static fn (Environment $environment): string => $environment->name, $suggestion->complete()),
                incomplete: $incomplete,
            );
        }, $this->for($project));
    }

    public function find(Project $project, string $id): ?ExternalSuggestion
    {
        return array_find($this->for($project, withDismissed: true), static fn (ExternalSuggestion $suggestion): bool => $suggestion->id === $id);
    }

    /**
     * @return list<ExternalSuggestion>
     */
    public function for(Project $project, bool $withDismissed = false): array
    {
        $environments = $project->environments()->where('kind', '!=', EnvironmentKind::Preview->value)->orderBy('id')->get();
        $services = $project->services()->whereIn('kind', array_map(static fn (ServiceKind $kind): string => $kind->value, self::CONSUMERS))->with('parent')->orderBy('id')->get();

        if ($services->isEmpty() || $environments->isEmpty()) {
            return [];
        }

        $present = ServiceInstance::query()->current()
            ->whereIn('service_id', $services->pluck('id')->all())
            ->whereIn('environment_id', $environments->pluck('id')->all())
            ->get(['service_id', 'environment_id'])
            ->map(static fn (ServiceInstance $instance): string => $instance->service_id.'|'.$instance->environment_id)
            ->flip();

        $rows = Variable::query()
            ->where('project_id', $project->id)
            ->whereIn('service_id', $services->pluck('id')->all())
            ->whereNull('connection_id')
            ->where('generated', false)
            ->with('targets')
            ->orderBy('id')
            ->get()
            ->filter(static fn (Variable $row): bool => $row->references === []);

        /** @var array<string, array{preset: ExternalPresetDefinition, entries: list<array{service: Service, environment: Environment, match: ExternalMatch}>}> $groups */
        $groups = [];
        $plain = [];

        foreach ($environments as $environment) {
            foreach ($services as $service) {
                if (! $present->has($service->id.'|'.$environment->id)) {
                    continue;
                }

                $values = [];

                foreach ($this->rowsIn($rows, $service, $environment) as $row) {
                    $plain[$row->id] ??= $this->variables->plaintext($project, $row);

                    if (! str_contains($plain[$row->id], '${{')) {
                        $values[$row->key] = $plain[$row->id];
                    }
                }

                foreach ($values === [] ? [] : ExternalMatcher::match($values) as $match) {
                    $key = $match->preset->id;

                    // Two URLs of one engine in one app are two databases.
                    if ($match->preset->kind === ExternalPresetKind::Database) {
                        $refs = array_keys($match->refs);
                        sort($refs);
                        $key .= ':'.implode(',', $refs);
                    }

                    $groups[$key] ??= ['preset' => $match->preset, 'entries' => []];
                    $groups[$key]['entries'][] = ['service' => $service, 'environment' => $environment, 'match' => $match];
                }
            }
        }

        $dismissed = $withDismissed ? [] : $project->settings->dismissedExternalSuggestions;
        $suggestions = [];

        foreach ($groups as $key => $group) {
            foreach ($this->split($group['entries']) as $entries) {
                $suggestion = $this->suggestion($key, $group['preset'], $entries);

                if ($suggestion->complete() !== [] && ! in_array($suggestion->id, $dismissed, true)) {
                    $suggestions[] = $suggestion;
                }
            }
        }

        return $suggestions;
    }

    /**
     * One group, or one per service when two services hold different
     * values for one field in the same environment.
     *
     * @param  list<array{service: Service, environment: Environment, match: ExternalMatch}>  $entries
     * @return list<list<array{service: Service, environment: Environment, match: ExternalMatch}>>
     */
    private function split(array $entries): array
    {
        $byEnvironment = [];

        foreach ($entries as $entry) {
            foreach ($entry['match']->fields as $field => $value) {
                if ($value !== '') {
                    $byEnvironment[$entry['environment']->id.'|'.$field][hash('sha256', $value)] = true;
                }
            }
        }

        // A field given twice with different values: two accounts, not one.
        if (array_all($byEnvironment, static fn (array $values): bool => count($values) === 1)) {
            return [$entries];
        }

        $byService = [];

        foreach ($entries as $entry) {
            $byService[$entry['service']->id][] = $entry;
        }

        return array_values($byService);
    }

    /**
     * @param  list<array{service: Service, environment: Environment, match: ExternalMatch}>  $entries
     */
    private function suggestion(string $key, ExternalPresetDefinition $preset, array $entries): ExternalSuggestion
    {
        $services = [];
        $environments = [];

        foreach ($entries as $entry) {
            $service = $entry['service'];
            $environment = $entry['environment'];
            $match = $entry['match'];
            $services[$service->id] = $service;
            $environments[$environment->id] ??= ['environment' => $environment, 'fields' => [], 'refs' => [], 'missing' => []];
            $environments[$environment->id]['fields'] = [...$match->fields, ...$environments[$environment->id]['fields']];
            $environments[$environment->id]['refs'][$service->id] = $match->refs;
        }

        // Missing per environment over what all its services give together.
        foreach ($environments as $id => $entry) {
            $missing = [];

            foreach ($entries as $candidate) {
                if ($candidate['environment']->id === $id) {
                    $missing = [...$missing, ...array_filter($candidate['match']->missing, static fn (string $field): bool => ($entry['fields'][$field] ?? '') === '')];
                }
            }

            $environments[$id]['missing'] = array_values(array_unique($missing));
        }

        $ids = array_map(static fn (Service $service): string => $service->public_id, array_values($services));
        sort($ids);

        return new ExternalSuggestion($key.'@'.implode(',', $ids), $preset, array_values($services), $environments);
    }

    /**
     * The service's own rows that apply to this environment by an
     * environment target (preview rows aren't a lasting environment's).
     *
     * @param  Collection<int, Variable>  $rows
     * @return Collection<int, Variable>
     */
    private function rowsIn(Collection $rows, Service $service, Environment $environment): Collection
    {
        return $rows->filter(static fn (Variable $row): bool => $row->service_id === $service->id
            && $row->targets->contains(static fn (VariableTarget $target): bool => $target->environment_id === $environment->id));
    }
}
