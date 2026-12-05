<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Protocol\V1\RequiredSecret;
use App\Models\Deployment;
use App\Services\Crypto\ProjectKeyring;
use App\Support\Variables\MissingSecretsMessage;

/**
 * Secrets the build says the app can't start without and launchroom can't
 * generate (`summary.requiredSecrets`: Rails's RAILS_MASTER_KEY) that a
 * deployment's variables don't have. Read twice (D118): before the build,
 * against what the service's last build asked for, so a known gap stops the
 * deployment in seconds instead of after a build of several minutes; and
 * after the build (App\Actions\Variables\CheckRequiredSecrets), against what
 * this build asks for. Fork previews get no secrets (docs/09 R20) and aren't
 * checked. Names only, never values.
 */
final readonly class MissingRequiredSecrets
{
    public function __construct(
        private ProjectKeyring $keyring,
    ) {}

    /**
     * Before the build: the secrets the service's last build asked for that
     * this deployment's variables don't have.
     *
     * @return list<RequiredSecret>
     */
    public function beforeBuild(Deployment $deployment): array
    {
        $previous = Deployment::query()
            ->where('service_instance_id', $deployment->service_instance_id)
            ->whereKeyNot($deployment->id)
            ->whereNotNull('plan')
            ->latest('id')
            ->first(['id', 'plan']);

        return $this->missing($deployment, $previous?->plan?->summary->requiredSecrets ?? []);
    }

    /**
     * After the build: the secrets this build asks for that are missing.
     *
     * @return list<RequiredSecret>
     */
    public function afterBuild(Deployment $deployment): array
    {
        return $this->missing($deployment, $deployment->plan?->summary->requiredSecrets ?? []);
    }

    /**
     * Why the deployment can't go on ("web needs RAILS_MASTER_KEY …"); null
     * when nothing is missing.
     *
     * @param  list<RequiredSecret>  $missing
     */
    public function message(Deployment $deployment, array $missing): ?string
    {
        if ($missing === []) {
            return null;
        }

        $deployment->loadMissing('serviceInstance.service');

        return MissingSecretsMessage::for($deployment->serviceInstance->service->name, $missing);
    }

    /**
     * @param  list<RequiredSecret>  $required
     * @return list<RequiredSecret>
     */
    private function missing(Deployment $deployment, array $required): array
    {
        $snapshot = $deployment->env_snapshot;

        if ($required === [] || $snapshot === null) {
            return [];
        }

        $deployment->loadMissing(['environment.project', 'serviceInstance.service']);

        if ($deployment->environment->secrets_withheld) {
            return [];
        }

        $env = $this->keyring->decryptSnapshot($deployment->environment->project, $deployment->public_id, $snapshot);

        return array_values(array_filter($required, static fn (RequiredSecret $secret): bool => ($env[$secret->name] ?? '') === ''));
    }
}
