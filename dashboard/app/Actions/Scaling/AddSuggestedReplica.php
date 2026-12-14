<?php

declare(strict_types=1);

namespace App\Actions\Scaling;

use App\Actions\Services\UpdateServiceSettings;
use App\Data\Services\ScalingSettings;
use App\Data\Services\UpdateServiceSettingsData;
use App\Exceptions\DomainRuleViolation;
use App\Models\ServiceInstance;
use App\Queries\ReplicaHints;
use Illuminate\Support\Facades\DB;

/**
 * "Add a replica" on the CPU-bound insight (D153, docs/15 §2.5): stages
 * the service's replicas + 1 through the settings action (Review & apply
 * then deploys it, like any scaling change). Only while the insight is
 * showing, so a second click or a stale page never adds two.
 */
final readonly class AddSuggestedReplica
{
    public function __construct(
        private UpdateServiceSettings $settings,
    ) {}

    public function handle(ServiceInstance $instance): ServiceInstance
    {
        return DB::transaction(function () use ($instance): ServiceInstance {
            $instance = ServiceInstance::query()->whereKey($instance->id)->with('service')->lockForUpdate()->firstOrFail();

            if (! ReplicaHints::visible($instance)) {
                throw DomainRuleViolation::on('replicas', 'This suggestion no longer applies.');
            }

            $scaling = ScalingSettings::from([...$instance->scaling->toArray(), 'replicas' => $instance->scaling->replicas + 1]);

            return $this->settings->handle($instance, new UpdateServiceSettingsData(scaling: $scaling));
        });
    }
}
