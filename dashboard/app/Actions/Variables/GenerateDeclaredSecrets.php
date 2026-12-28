<?php

declare(strict_types=1);

namespace App\Actions\Variables;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Protocol\V1\GeneratedSecret;
use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\ServiceSpec;
use App\Data\Specs\VariableSpec;
use App\Data\Variables\VariableTargetRow;
use App\Enums\AuditAction;
use App\Enums\EnvironmentKind;
use App\Enums\VariableType;
use App\Events\CanvasChanged;
use App\Exceptions\UnresolvedReferences;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\Variable;
use App\Models\VariableTarget;
use App\Queries\CurrentEnvironmentSpec;
use App\Services\Crypto\ProjectKeyring;
use App\Services\Deployments\DeploymentSnapshots;
use App\Services\Environments\EnvironmentRevisions;
use App\Services\Variables\ProductionSecretPolicy;
use App\Services\Variables\SpecVariableResolver;
use App\Services\Variables\VariableStore;
use App\Support\Audit\AuditNames;
use App\Support\Variables\GeneratedValues;

/**
 * Creates the runtime secrets a deployment's build summary declares
 * (`summary.generatedSecrets`, D86: Laravel's APP_KEY) that its service
 * doesn't have in its environment, once the image is known and before
 * anything runs with the env.
 *
 * - Each one becomes an ordinary secret variable of the service, targeted at
 *   the deployment's environment, with its generator as the value
 *   (`${{ secret(32) }}`), so copies to other environments get a fresh one.
 *   A worker or cron inherits the app's key (docs/06 §3.2): both run the
 *   same code and must share it. Only when the app sees the key in a way a
 *   process doesn't inherit (a shared opt-in) does the process get a
 *   reference to the app's (`${{api.APP_KEY}}`).
 * - A variable the service already sees wins (its own, shared, connection
 *   or branch rows, in the deployment's env or in the current intent); a
 *   secret withheld from a fork preview counts as missing.
 * - The rows are also written into a new applied revision on top of the
 *   last one (like domains, ApplyDomainRoutes), so they don't show up as
 *   staged changes and Discard can't remove them.
 * - The deployment's env snapshot gets the value the service has in the
 *   last applied revision, also one another deployment created meanwhile.
 * - The project row lock (the variable write path's) plus re-checking
 *   under it keep concurrent deploys from creating two values.
 *
 * Build-scoped secrets (`scope: build`, Next.js's
 * NEXT_SERVER_ACTIONS_ENCRYPTION_KEY, OD5) are part of the image: the build
 * that declared them ran without, so they are created for the **next**
 * build. They stay a staged change and never enter this deployment's env.
 * With `shared: service` every non-fork environment of the service gets the
 * same value (copied from the service's existing row, else a fresh one,
 * stored as a value so environment copies keep it): "build once, promote
 * everywhere" keeps one build key, and server action ids stay valid across
 * deploys and build servers; while "production secrets must differ from
 * preview" is on, production and previews don't copy each other's value.
 * Fork previews never get secrets (docs/09 R20), so their builds make their
 * own. The summary comes from a build server: build-scoped and shared
 * declarations count only for the keys launchroomd's presets declare
 * (GeneratedSecret::BUILD_SCOPED). Workers and crons run their app's image
 * and get nothing.
 */
final readonly class GenerateDeclaredSecrets
{
    public function __construct(
        private VariableStore $store,
        private CurrentEnvironmentSpec $current,
        private SpecVariableResolver $resolver,
        private ProjectKeyring $keyring,
        private DeploymentSnapshots $snapshots,
        private RecordAuditEvent $audit,
        private ProductionSecretPolicy $policy,
    ) {}

    /**
     * @return list<string> the keys added to the deployment's env
     */
    public function handle(Deployment $deployment): array
    {
        // The report comes from the build server: only declarations
        // launchroomd's presets make are acted on (GeneratedSecret::isTrusted()).
        $declared = array_values(array_filter($deployment->plan?->summary->generatedSecrets ?? [], static fn (GeneratedSecret $secret): bool => $secret->isTrusted()));
        $snapshot = $deployment->env_snapshot;

        if ($declared === [] || $snapshot === null) {
            return [];
        }

        $deployment->loadMissing(['environment.project', 'serviceInstance.service']);
        $project = $deployment->environment->project;
        $env = $this->keyring->decryptSnapshot($project, $deployment->public_id, $snapshot);
        $missing = array_values(array_filter($declared, static fn (GeneratedSecret $secret): bool => ($env[$secret->name] ?? '') === ''));

        if ($missing === []) {
            return [];
        }

        return $this->store->write($project, function () use ($project, $deployment, $missing, $env): array {
            Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
            $environment = Environment::query()->whereKey($deployment->environment_id)->with('lastAppliedRevision')->lockForUpdate()->firstOrFail();
            $service = $deployment->serviceInstance->service;
            $intent = $this->current->get($environment);
            $own = $intent->service($service->public_id);

            if (! $own instanceof ServiceSpec) {
                return [];
            }

            $parent = $own->parentId === null ? null : $intent->service($own->parentId);
            /** @var array<string, Variable> $created */
            $created = [];

            foreach ($missing as $secret) {
                if ($this->sees($own, $intent, $secret->name)) {
                    continue;
                }

                if ($secret->scope === 'build') {
                    if (! $environment->secrets_withheld && ! $own->kind->requiresParent()) {
                        $this->createForNextBuild($project, $environment, $deployment, $service, $secret);
                    }

                    continue;
                }

                if ($own->kind->requiresParent()) {
                    if (! $parent instanceof ServiceSpec || ! $this->sees($parent, $intent, $secret->name)) {
                        continue;
                    }

                    $value = '${{'.$parent->slug.'.'.$secret->name.'}}';
                } else {
                    $value = $secret->expression();
                }

                $variable = $this->store->create($project, $service, $secret->name, $value, VariableType::Secret, [VariableTargetRow::environment($environment->id)]);
                $created[$secret->name] = $variable;

                $this->audit->handle(new AuditEntryData(
                    action: AuditAction::VariableCreated,
                    actor: AuditActor::system(),
                    teamId: $project->team_id,
                    subjectType: 'variable',
                    subjectId: $variable->public_id,
                    meta: [...AuditNames::service($service), 'key' => $variable->key, 'type' => $variable->type->value, 'generated' => true, 'deployment' => $deployment->public_id],
                ));
            }

            $applied = $created === []
                ? $environment->lastAppliedRevision?->spec
                : $this->applyToRevision($environment, $service->public_id, $deployment->serviceInstance->public_id, array_values($created));
            $added = [];

            // Also keys another deployment created meanwhile (its row is
            // applied, this snapshot predates it): every deployment runs
            // with the one value.
            foreach ($missing as $secret) {
                if ($secret->scope === 'build') {
                    continue;
                }

                $value = $this->valueOf($project, $applied, $service->public_id, $secret->name, $created[$secret->name] ?? null);

                if ($value !== null && $value !== '') {
                    $env[$secret->name] = $value;
                    $added[] = $secret->name;
                }
            }

            if ($added !== []) {
                $this->snapshots->store($project, $deployment, $env);
            }

            if ($created !== []) {
                CanvasChanged::forProject($project);
            }

            return $added;
        });
    }

    /**
     * A build-scoped secret for the service's next build in $environment
     * (staged, see the class doc). `shared: service` reuses the value the
     * service already has in another environment.
     */
    private function createForNextBuild(Project $project, Environment $environment, Deployment $deployment, Service $service, GeneratedSecret $secret): void
    {
        $value = $secret->expression();

        if ($secret->shared === 'service') {
            $existing = $this->sharedSource($project, $environment, $service, $secret->name);
            // A value, not the generator: copies to new environments keep it.
            $value = $existing instanceof Variable ? $this->store->plaintext($project, $existing) : GeneratedValues::evaluate($value);
        }

        $variable = $this->store->create($project, $service, $secret->name, $value, VariableType::Secret, [VariableTargetRow::environment($environment->id)]);

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::VariableCreated,
            actor: AuditActor::system(),
            teamId: $project->team_id,
            subjectType: 'variable',
            subjectId: $variable->public_id,
            meta: [...AuditNames::service($service), 'key' => $variable->key, 'type' => $variable->type->value, 'generated' => true, 'deployment' => $deployment->public_id, 'scope' => 'build', 'shared' => $secret->shared ?? 'environment'],
        ));

        CanvasChanged::forProject($project);
    }

    /**
     * The row whose value a `shared: service` secret copies: the service's
     * oldest secret of that key, except, while "production secrets must
     * differ from preview" is on (docs/06 §3.1), one with production's
     * value for a preview and one that applies to previews for production
     * (those get a fresh value instead).
     */
    private function sharedSource(Project $project, Environment $environment, Service $service, string $key): ?Variable
    {
        $rows = Variable::query()
            ->where('project_id', $project->id)
            ->where('service_id', $service->id)
            ->whereNull('connection_id')
            ->where('key', $key)
            ->where('type', VariableType::Secret->value)
            ->with('targets')
            ->oldest('id')
            ->get();

        if (! $environment->kind->checksProductionSecrets() || ! $this->policy->enabled($project)) {
            return $rows->first();
        }

        if ($environment->kind === EnvironmentKind::Preview) {
            $macs = $this->policy->productionSecretMacs($project);

            return $rows->first(fn (Variable $row): bool => ! $this->policy->equalsProduction($project, $row, $macs));
        }

        $previews = Environment::query()->where('project_id', $project->id)->where('kind', EnvironmentKind::Preview->value)->pluck('id')->all();

        return $rows->first(static fn (Variable $row): bool => ! $row->targets->contains(static fn (VariableTarget $target): bool => $target->all_previews || in_array($target->environment_id, $previews, true)));
    }

    /**
     * Whether $service has $key in its environment: any row (own, shared,
     * connection, branch) that isn't a secret withheld from a fork preview.
     */
    private function sees(ServiceSpec $service, EnvironmentSpec $spec, string $key): bool
    {
        return array_any($spec->variablesInPrecedence($service), static fn (VariableSpec $variable): bool => $variable->key === $key && ! $variable->withheld);
    }

    /**
     * Adds the new rows to the service in a new applied revision on top of
     * the last one. Returns that revision's spec, or null when the service
     * isn't part of it (the rows then stay staged for the next deploy).
     *
     * @param  list<Variable>  $created
     */
    private function applyToRevision(Environment $environment, string $serviceId, string $instanceId, array $created): ?EnvironmentSpec
    {
        $base = $environment->lastAppliedRevision?->spec;
        $applied = $base?->service($serviceId);

        if (! $base instanceof EnvironmentSpec || ! $applied instanceof ServiceSpec || $applied->instanceId !== $instanceId) {
            return null;
        }

        $intent = $this->current->get($environment)->service($serviceId);
        $variables = $applied->variables;

        foreach ($created as $variable) {
            $spec = $intent?->variables[$variable->public_id] ?? null;

            if ($spec instanceof VariableSpec) {
                $variables[$variable->public_id] = $spec;
            }
        }

        $service = clone $applied;
        $service->variables = $variables;
        $spec = clone $base;
        $spec->services = [...$base->services, $serviceId => $service];
        $keys = implode(', ', array_map(static fn (Variable $variable): string => $variable->key, $created));

        return EnvironmentRevisions::apply($environment, $spec, "Generated {$keys} for {$applied->name}", null)->spec;
    }

    /**
     * The value of $key for the service in the applied revision, else (the
     * service isn't part of it) the plaintext of a row just generated.
     */
    private function valueOf(Project $project, ?EnvironmentSpec $applied, string $serviceId, string $key, ?Variable $created): ?string
    {
        $service = $applied?->service($serviceId);

        if ($applied instanceof EnvironmentSpec && $service instanceof ServiceSpec) {
            try {
                return $this->resolver->resolve($project, $applied, $service)->get($key);
            } catch (UnresolvedReferences) {
                return null;
            }
        }

        return $created instanceof Variable && $created->references === [] ? $this->store->plaintext($project, $created) : null;
    }
}
