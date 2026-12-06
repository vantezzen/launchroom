<?php

declare(strict_types=1);

namespace App\Actions\Security;

use App\Data\Protocol\V1\SecurityPatchResult;
use App\Enums\DeploymentFailureClass;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\Security\PatchOutcome;
use App\Enums\Security\SecurityPatchStatus;
use App\Jobs\Security\EvaluateSecurityFindingsJob;
use App\Models\Deployment;
use App\Models\Security\SecurityPatch;
use App\Support\Security\PatchRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Closes the pending security patch rows of a deployment (D140, docs/04
 * §15, the contract of docs/22 §5.7) once its outcome is known:
 *
 * - live, and past probation when it has one (an automatic rollback in
 *   probation is a failure): what the build did decides, `applied` (and
 *   `already_fixed`, `not_found`: nothing left to fix) is deployed, any
 *   other skip failed with its reason; PHP and FrankenPHP (a rebuild
 *   alone updates them, PatchRules::REBUILDS) are deployed;
 * - failed or cancelled: failed;
 * - superseded after it went live: rolled back (a newer automatic
 *   rollback) is failed, else as live; superseded before it went live and
 *   not taken over by the newer deployment: failed.
 *
 * Failures are plain words, never build output. Idempotent; the security
 * center re-evaluates the team after commit.
 */
final readonly class FinishSecurityPatches
{
    public function handle(Deployment $deployment, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();

        return DB::transaction(function () use ($deployment, $now): int {
            $deployment = Deployment::query()->whereKey($deployment->id)->firstOrFail();
            $rows = SecurityPatch::query()
                ->where('deployment_id', $deployment->id)
                ->where('status', SecurityPatchStatus::Pending->value)
                ->lockForUpdate()
                ->get();

            if ($rows->isEmpty()) {
                return 0;
            }

            $outcome = $this->outcome($deployment, $now);

            if ($outcome === null) {
                return 0;
            }

            $results = [];

            foreach ($deployment->securityPatchResults() as $result) {
                $results[$result->key()] = $result;
            }

            foreach ($rows as $row) {
                if ($outcome !== true) {
                    $row->transitionTo(SecurityPatchStatus::Failed, $outcome);

                    continue;
                }

                $this->byResult($row, $results["{$row->ecosystem} {$row->name} {$row->from_version}"] ?? null, $deployment);
            }

            dispatch(new EvaluateSecurityFindingsJob($deployment->team_id))->afterCommit();

            return $rows->count();
        });
    }

    /**
     * True: live (the build's results decide); a string: failed with that
     * reason; null: not decided yet.
     */
    private function outcome(Deployment $deployment, CarbonImmutable $now): true|string|null
    {
        return match ($deployment->status) {
            DeploymentStatus::Active => $deployment->probation_until !== null && $deployment->probation_until->isAfter($now) ? null : true,
            DeploymentStatus::Failed => in_array($deployment->failure_class, [DeploymentFailureClass::BuildError, DeploymentFailureClass::BuildTimeout, DeploymentFailureClass::PlanError], true)
                ? 'The build failed, so the update didn’t go live'
                : 'The deployment failed, so the update didn’t go live',
            DeploymentStatus::Cancelled => 'The deployment was cancelled before the update went live',
            DeploymentStatus::Superseded => $this->superseded($deployment),
            default => null,
        };
    }

    private function superseded(Deployment $deployment): true|string
    {
        if ($deployment->went_live_at === null) {
            return 'A newer deployment replaced it before the update went live';
        }

        $rolledBack = Deployment::query()
            ->where('service_instance_id', $deployment->service_instance_id)
            ->where('id', '>', $deployment->id)
            ->where('trigger', DeploymentTrigger::Rollback->value)
            ->whereNotNull('rollback_reason')
            ->where('created_at', '>=', $deployment->went_live_at)
            ->exists();

        return $rolledBack ? 'launchroom rolled it back after it went live, because the app stopped working' : true;
    }

    private function byResult(SecurityPatch $row, ?SecurityPatchResult $result, Deployment $deployment): void
    {
        // PHP and FrankenPHP: the rebuild on the newest image is the update; the
        // next inventory shows the version it runs (still affected: AutoFix says so).
        if (PatchRules::isRebuild($row->ecosystem, $row->name)) {
            $row->transitionTo(SecurityPatchStatus::Deployed);

            return;
        }

        if (! $result instanceof SecurityPatchResult) {
            $row->transitionTo(SecurityPatchStatus::Failed, $deployment->security_patches === null
                ? 'The build servers need a newer launchroom version for security updates'
                : 'The build didn’t report the update');

            return;
        }

        if ($result->status === PatchOutcome::Applied) {
            $row->forceFill(['to_version' => (string) $result->to, 'lockfile' => $result->source])->save();
            $row->transitionTo(SecurityPatchStatus::Deployed);

            return;
        }

        if ($result->reason?->isMoot() === true) {
            // Nothing left to patch: the new build doesn't run the affected version.
            $row->transitionTo(SecurityPatchStatus::Deployed);

            return;
        }

        $row->forceFill(['lockfile' => $result->source])->save();
        $row->transitionTo(SecurityPatchStatus::Failed, 'Not updated: '.($result->reason?->label() ?? 'the build skipped it'));
    }
}
