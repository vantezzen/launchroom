<?php

declare(strict_types=1);

namespace App\Actions\External;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Connections\CreateConnection;
use App\Actions\Services\CreateService;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Services\CreateServiceData;
use App\Data\Services\ExternalSource;
use App\Data\Variables\VariableTargetRow;
use App\Enums\AuditAction;
use App\Enums\ConnectionMode;
use App\Enums\ConnectionStyle;
use App\Enums\EnvironmentKind;
use App\Enums\ServiceKind;
use App\Enums\VariableExposure;
use App\Enums\VariableType;
use App\Events\CanvasChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\CanvasLayout;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Variable;
use App\Queries\External\ExternalSuggestion;
use App\Queries\External\ExternalSuggestions;
use App\Services\External\ExternalServiceCheck;
use App\Services\External\ExternalValues;
use App\Services\Variables\VariableStore;
use App\Support\Connections\ConnectionVariables;
use App\Support\External\ExternalPresetVariables;

/**
 * "Put on the canvas" (D162): one outside service found in the apps'
 * variables becomes an external service node. In one transaction, so it is
 * one set of staged changes in Review & apply:
 *
 * - the node, in every lasting environment, holding the found values in
 *   each environment where all of them are there (the others say "Missing
 *   values" and keep their variables);
 * - a connection from every app that named it;
 * - the apps' variables in those environments become references to the
 *   node's rows (`${{stripe.STRIPE_SECRET_KEY}}`): moved, not copied, under
 *   the names the apps already read. A row also targeting other
 *   environments keeps its value there. Previews follow when the node's
 *   previews get values (staging's, by default).
 *
 * The suggestion is found again from the stored variables by its id: the
 * browser never sends a value. A secret stays one, also where the preset
 * shows the field, unless the person may reveal it (docs/09 R9). The check
 * runs after the commit. Audited with names only.
 */
final readonly class MoveVariablesToExternalService
{
    public function __construct(
        private ExternalSuggestions $suggestions,
        private CreateService $createService,
        private CreateConnection $createConnection,
        private ExternalPresetVariables $presets,
        private ExternalValues $values,
        private ExternalServiceCheck $check,
        private VariableStore $variables,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @throws DomainRuleViolation when the suggestion is gone or its values don't pass
     */
    public function handle(Project $project, string $suggestionId, ?User $user, AuditActor $actor): Service
    {
        $suggestion = $this->suggestions->find($project, $suggestionId)
            ?? throw DomainRuleViolation::on('suggestion', 'These variables changed since the page loaded. Look again.');
        $preset = $suggestion->preset;
        $source = new ExternalSource($preset->id);
        $moved = [];
        // Asked before the move deletes the apps' rows.
        $secrets = array_map(static fn (array $entry): array => array_keys(array_filter(
            $entry['secrets'],
            static fn (array $rows): bool => ! ExternalServiceCheck::mayUse($user, $rows),
        )), $suggestion->environments);

        $node = $this->variables->write($project, function () use ($project, $suggestion, $source, $user, $actor, $secrets, &$moved): Service {
            $node = $this->createService->handle($project, new CreateServiceData(
                name: $suggestion->preset->defaultName(),
                kind: ServiceKind::External,
                source: $source,
            ), $user, $actor);

            foreach ($suggestion->complete() as $environment) {
                $entry = $suggestion->environments[$environment->id];

                try {
                    $rows = $this->presets->rows($source, $entry['fields'], $secrets[$environment->id]);
                } catch (DomainRuleViolation) {
                    // A value the preset refuses (not an email address): it stays on the apps.
                    continue;
                }

                $instance = ServiceInstance::query()->where('service_id', $node->id)->where('environment_id', $environment->id)->first();

                if (! $instance instanceof ServiceInstance) {
                    continue;
                }

                $this->values->write($instance, $rows, $user);
                $moved[$environment->id] = $environment;
            }

            if ($moved === []) {
                throw DomainRuleViolation::on('suggestion', "The values don’t pass {$suggestion->preset->label()}’s checks. Add it by hand from Add a service.");
            }

            $previews = $this->values->previewSource($node, $source, $project) instanceof Environment;
            $this->place($node, $suggestion);

            foreach ($suggestion->services as $service) {
                $this->createConnection->handle($service, $node, ConnectionMode::Private, $this->style($suggestion, $service, $node), $user, $actor);
                $this->rewrite($project, $service, $node, $suggestion, $moved, $previews, $user);
            }

            return $node;
        }, 'suggestion');

        // The read-only check, outside the transaction (it may call the provider).
        foreach ($moved as $environment) {
            $instance = ServiceInstance::query()->where('service_id', $node->id)->where('environment_id', $environment->id)->first();

            if ($instance instanceof ServiceInstance) {
                $mayLogIn = array_intersect(ExternalServiceCheck::LOGIN, $secrets[$environment->id]) === [];
                $instance->forceFill(['external_check' => $this->check->check($source, $this->values->current($instance), $mayLogIn, in_array('SMTP_HOST', $secrets[$environment->id], true))])->save();
            }
        }

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServiceExternalFromVariables,
            actor: $actor,
            teamId: $project->team_id,
            subjectType: 'service',
            subjectId: $node->public_id,
            meta: [
                'preset' => $preset->id,
                'services' => array_map(static fn (Service $service): string => $service->public_id, $suggestion->services),
                'environments' => array_values(array_map(static fn (Environment $environment): string => $environment->public_id, $moved)),
                'keys' => array_values(array_unique(array_merge(...array_map($suggestion->keysOf(...), $suggestion->services)))),
            ],
        ));
        CanvasChanged::forProject($project->id);

        return $node;
    }

    /**
     * Right of the first app that uses it, in every environment where that
     * app has a saved spot (elsewhere the canvas finds a free one).
     */
    private function place(Service $node, ExternalSuggestion $suggestion): void
    {
        $first = $suggestion->services[0]->public_id;

        foreach (CanvasLayout::query()->whereIn('environment_id', array_keys($suggestion->environments))->get() as $layout) {
            $spot = $layout->positions[$first] ?? null;

            if ($spot !== null) {
                $layout->positions = [...$layout->positions, $node->public_id => ['x' => $spot['x'] + 360, 'y' => $spot['y']]];
                $layout->save();
            }
        }
    }

    /**
     * The style whose names cover most of what the app reads now; the
     * framework default on a tie.
     */
    private function style(ExternalSuggestion $suggestion, Service $service, Service $node): ConnectionStyle
    {
        $source = $node->source instanceof ExternalSource ? $node->source : new ExternalSource($suggestion->preset->id);
        $keys = $suggestion->keysOf($service);
        $best = ConnectionVariables::defaultStyle($service, $node);
        $score = count(array_intersect($keys, array_keys($this->presets->connectionVariables($source, $best, $node->slug))));

        foreach (ExternalPresetVariables::styles($source) as $style) {
            $covered = count(array_intersect($keys, array_keys($this->presets->connectionVariables($source, $style, $node->slug))));

            if ($covered > $score) {
                [$best, $score] = [$style, $covered];
            }
        }

        return $best;
    }

    /**
     * The service's rows named in the suggestion: their targets in the
     * moved environments (and all previews, when the node's previews get
     * values) get a config row referencing the node; what other targets
     * the row had keeps the old value.
     *
     * @param  array<int, Environment>  $moved
     */
    private function rewrite(Project $project, Service $service, Service $node, ExternalSuggestion $suggestion, array $moved, bool $previews, ?User $user): void
    {
        /** @var array<string, string> $refs the app's variable => the node's row, over the moved environments */
        $refs = [];

        foreach ($moved as $id => $environment) {
            $refs = [...$refs, ...$suggestion->environments[$id]['refs'][$service->id] ?? []];
        }

        if ($refs === []) {
            return;
        }

        $secret = Variable::query()->where('service_id', $node->id)->whereNull('connection_id')->where('type', VariableType::Secret->value)->pluck('key')->all();

        $rows = Variable::query()
            ->where('project_id', $project->id)
            ->where('service_id', $service->id)
            ->whereNull('connection_id')
            ->whereIn('key', array_keys($refs))
            ->with('targets')
            ->lockForUpdate()
            ->get();

        foreach ($rows as $row) {
            $into = [];
            $keep = [];

            foreach ($row->targets as $target) {
                $moves = $target->environment_id !== null
                    ? isset($moved[$target->environment_id]) && $moved[$target->environment_id]->kind !== EnvironmentKind::Preview
                    : $previews && $target->all_previews && $target->branch_pattern === null;

                $moves ? $into[] = VariableTargetRow::of($target) : $keep[] = VariableTargetRow::of($target);
            }

            if ($into === [] || $row->references !== []) {
                continue;
            }

            // A variable the browser reads can't point to a secret: it keeps its value.
            if (VariableExposure::isBrowserInlined($row->key) && in_array($refs[$row->key], $secret, true)) {
                continue;
            }

            $keep === [] ? $row->delete() : $this->variables->replaceTargets($row, $keep);
            $this->variables->touch($row->key);
            // A reference isn't a secret: the node's row is.
            $this->variables->create($project, $service, $row->key, '${{'.$node->slug.'.'.$refs[$row->key].'}}', VariableType::Config, $into, actor: $user);
        }
    }
}
