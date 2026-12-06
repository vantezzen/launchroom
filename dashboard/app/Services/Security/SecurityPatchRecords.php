<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Data\Security\SecurityPatchCandidate;
use App\Enums\Security\SecurityPatchStatus;
use App\Jobs\Security\EvaluateSecurityFindingsJob;
use App\Models\Deployment;
use App\Models\Security\SecurityPatch;
use App\Models\ServiceInstance;

/**
 * The `security_patches` rows of the build side (D140, docs/22 §5.7, the
 * contract of S1's h-s1): one row per instance, package and version an
 * attempt fixes. A deployment that carries patches takes over the open
 * (pending) row of each, or starts a new one, inside the caller's
 * transaction; the security center re-evaluates the team after commit.
 */
final readonly class SecurityPatchRecords
{
    /**
     * Pending rows for $candidates, pointing at $deployment (null: waiting
     * for a security deployment to start).
     *
     * @param  list<SecurityPatchCandidate>  $candidates
     */
    public function attach(ServiceInstance $app, array $candidates, ?Deployment $deployment): int
    {
        $touched = 0;
        $instances = [];

        foreach ($candidates as $candidate) {
            foreach ($candidate->instanceIds as $instanceId) {
                $instance = $instances[$instanceId] ??= ServiceInstance::query()->with('environment')->find($instanceId);

                if (! $instance instanceof ServiceInstance) {
                    continue;
                }

                $row = SecurityPatch::query()
                    ->where('service_instance_id', $instanceId)
                    ->where('ecosystem', $candidate->patch->ecosystem)
                    ->where('name', $candidate->patch->name)
                    ->where('from_version', $candidate->patch->version)
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                if ($row instanceof SecurityPatch && $row->status === SecurityPatchStatus::Pending) {
                    if ($deployment instanceof Deployment && $row->deployment_id !== $deployment->id) {
                        $row->forceFill(['deployment_id' => $deployment->id, 'to_version' => $candidate->patch->fixed])->save();
                        $touched++;
                    }

                    continue;
                }

                SecurityPatch::query()->create([
                    'team_id' => $instance->team_id,
                    'project_id' => $instance->environment->project_id,
                    'environment_id' => $instance->environment_id,
                    'service_instance_id' => $instance->id,
                    'deployment_id' => $deployment?->id,
                    'ecosystem' => $candidate->patch->ecosystem,
                    'name' => $candidate->patch->name,
                    'from_version' => $candidate->patch->version,
                    'to_version' => $candidate->patch->fixed,
                    'started_at' => now(),
                ]);
                $touched++;
            }
        }

        if ($touched > 0) {
            dispatch(new EvaluateSecurityFindingsJob($app->team_id))->afterCommit();
        }

        return $touched;
    }
}
