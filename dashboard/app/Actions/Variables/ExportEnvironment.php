<?php

declare(strict_types=1);

namespace App\Actions\Variables;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Api\ResolvedEnvData;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Specs\ServiceSpec;
use App\Enums\AuditAction;
use App\Enums\EnvironmentKind;
use App\Enums\Permission;
use App\Enums\WithheldReason;
use App\Models\AuditEvent;
use App\Models\Environment;
use App\Models\EnvironmentRevision;
use App\Models\Service;
use App\Models\User;
use App\Models\Variable;
use App\Queries\CurrentEnvironmentSpec;
use App\Services\Variables\ProductionSecretMarks;
use App\Services\Variables\SpecVariableResolver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The resolved env of a service for `env pull` and `run` (docs/16 §3.3):
 * the same resolver as deploys, over the last deployed revision (the
 * current intent before the first deploy). Secrets and config values that
 * embed one (secret taint, docs/09 R16a) are included only when asked for
 * and the user may reveal secrets (∩ the token's abilities; outside
 * production only, D182: not the ones production uses or used); otherwise
 * their keys are listed as withheld with the reason. Every export is audited, never with
 * values.
 */
final readonly class ExportEnvironment
{
    public function __construct(
        private CurrentEnvironmentSpec $currentSpec,
        private SpecVariableResolver $resolver,
        private ProductionSecretMarks $production,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Environment $environment, Service $service, User $user, bool $withSecrets, AuditActor $actor): ResolvedEnvData
    {
        $environment->loadMissing(['project', 'lastAppliedRevision']);
        $revision = $environment->lastAppliedRevision;
        $spec = $revision instanceof EnvironmentRevision ? $revision->spec : $this->currentSpec->get($environment);
        $serviceSpec = $spec->service($service->public_id);

        if (! $serviceSpec instanceof ServiceSpec) {
            throw (new ModelNotFoundException)->setModel(Service::class);
        }

        $values = $this->resolver->resolve($environment->project, $spec, $serviceSpec)->all();
        $tainted = $this->resolver->taint($environment->project, $spec)->taintedKeys($serviceSpec->slug);
        $gate = Gate::forUser($user);
        $all = $withSecrets && $gate->allows('revealSecrets', [Variable::class, $environment->project]);
        $outsideProduction = $withSecrets && ! $all && $gate->allows('revealOutsideProduction', [Variable::class, $environment]);
        $refused = match (true) {
            $all => [],
            $outsideProduction => $this->resolver->taint($environment->project, $spec, $this->production)->taintedKeys($serviceSpec->slug),
            default => $tainted,
        };
        $withheld = [];

        foreach ($refused as $key) {
            if (array_key_exists($key, $values)) {
                unset($values[$key]);
                $withheld[] = $key;
            }
        }

        ksort($values);

        DB::transaction(fn (): AuditEvent => $this->audit->handle(new AuditEntryData(
            action: AuditAction::EnvExported,
            actor: $actor,
            teamId: $environment->team_id,
            subjectType: 'service',
            subjectId: $service->public_id,
            meta: [
                'environment' => $environment->public_id,
                'keys' => count($values),
                'with_secrets' => array_intersect($tainted, array_keys($values)) !== [],
                'revision' => $revision?->number,
            ],
        )));

        return new ResolvedEnvData(
            $values,
            $withheld,
            $revision?->number,
            $withheld === [] ? null : $this->reason($user, $environment, $withSecrets, $outsideProduction),
        );
    }

    /**
     * Why secrets were left out. The role comes before the token: a new
     * token wouldn't help someone whose role can't read them.
     */
    private function reason(User $user, Environment $environment, bool $withSecrets, bool $outsideProduction): WithheldReason
    {
        if (! $withSecrets) {
            return WithheldReason::NotRequested;
        }

        if ($outsideProduction) {
            return WithheldReason::UsedInProduction;
        }

        if ($user->roleAllows($environment->team_id, Permission::RevealSecrets)) {
            return WithheldReason::Token;
        }

        if (! $user->roleAllows($environment->team_id, Permission::RevealNonProductionSecrets)) {
            return WithheldReason::Role;
        }

        return $environment->kind === EnvironmentKind::Production ? WithheldReason::Production : WithheldReason::Token;
    }
}
