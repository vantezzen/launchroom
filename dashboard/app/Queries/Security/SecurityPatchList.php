<?php

declare(strict_types=1);

namespace App\Queries\Security;

use App\Data\Protocol\V1\SecurityPatch;
use App\Data\Security\SecurityPatchCandidate;
use App\Enums\EnvironmentKind;
use App\Enums\Security\AutoFixState;
use App\Enums\Security\PatchOutcome;
use App\Enums\Security\SecurityFindingStatus;
use App\Enums\Security\SecurityPatchStatus;
use App\Enums\ServiceKind;
use App\Models\Deployment;
use App\Models\Security\SecurityFinding;
use App\Models\Security\SecurityPatch as SecurityPatchRecord;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Support\Protocol\Limits;
use App\Support\Security\PatchRules;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The security patches a build of an app sends (D140, docs/04 §15): the
 * open findings of the app and of its workers and crons (they run its
 * image) that an automatic fix covers (AutoFix, rule A9 of docs/22 §5.2),
 * and the patches the live build applied, so a later build keeps them
 * while the repository's lockfile still asks for the old version.
 *
 * A patch that failed before (its finding's AutoFix state is `failed`) is
 * left out of every build, a user's deploy included, until
 * StartSecurityUpdates schedules a retry (a newer fixed version, or a
 * user's deploy went live since): a pending attempt brings it back.
 * Previews and services with Security updates off get none.
 */
final class SecurityPatchList
{
    /** Findings whose package the build should patch, by AutoFix state. */
    private const array STATES = [AutoFixState::Expected, AutoFixState::Pending, AutoFixState::Stalled];

    /**
     * @return list<SecurityPatchCandidate>
     */
    public function for(ServiceInstance $app): array
    {
        $app->loadMissing(['service', 'environment', 'activeDeployment']);

        if ($app->service->kind !== ServiceKind::App || $app->environment->kind === EnvironmentKind::Preview || ! $app->security_updates) {
            return [];
        }

        $instances = $this->instances($app);
        $states = array_map(static fn (AutoFixState $state): string => $state->value, self::STATES);
        $attempts = static fn (SecurityPatchStatus $status) => SecurityPatchRecord::query()
            ->whereIn('service_instance_id', array_keys($instances))
            ->where('status', $status->value)
            ->select(['service_instance_id', 'ecosystem', 'name', 'from_version']);
        $of = static fn (SecurityPatchStatus $status): Closure => static fn (QueryBuilder $rows) => $rows->fromSub($attempts($status), 'p')
            ->whereColumn('p.service_instance_id', 'security_findings.service_instance_id')
            ->whereColumn('p.ecosystem', 'security_findings.ecosystem')
            ->whereColumn('p.name', 'security_findings.name')
            ->whereColumn('p.from_version', 'security_findings.version');

        $findings = SecurityFinding::query()
            ->whereIn('service_instance_id', array_keys($instances))
            ->where('status', SecurityFindingStatus::Open->value)
            ->whereNotNull('fixed_version')
            ->where(static fn (Builder $query) => $query
                // The state may be older than the attempt (the image isn't scanned yet).
                ->where(static fn (Builder $open) => $open->whereIn('auto_fix', $states)->whereNotExists($of(SecurityPatchStatus::Failed)))
                ->orWhereExists($of(SecurityPatchStatus::Pending)))
            ->orderBy('id')
            ->get(['id', 'service_instance_id', 'ecosystem', 'name', 'version', 'fixed_version']);

        /** @var array<string, SecurityPatchCandidate> $byKey */
        $byKey = [];

        foreach ($findings as $finding) {
            $patch = self::patchOf($finding->ecosystem, $finding->name, $finding->version, (string) $finding->fixed_version);

            if (! $patch instanceof SecurityPatch) {
                continue;
            }

            $current = $byKey[$patch->key()] ?? null;

            if ($current === null) {
                $byKey[$patch->key()] = new SecurityPatchCandidate($patch, [$finding->service_instance_id]);

                continue;
            }

            $fixed = self::compare($patch->fixed, $current->patch->fixed) > 0 ? $patch->fixed : $current->patch->fixed;
            $byKey[$patch->key()] = new SecurityPatchCandidate(
                new SecurityPatch($patch->ecosystem, $patch->name, $patch->version, $fixed),
                array_values(array_unique([...$current->instanceIds, $finding->service_instance_id])),
            );
        }

        foreach ($this->carried($app->activeDeployment) as $patch) {
            $byKey[$patch->key()] ??= new SecurityPatchCandidate($patch, []);
        }

        return array_slice(array_values($byKey), 0, Limits::SECURITY_PATCHES);
    }

    public static function patchOf(string $ecosystem, string $name, string $version, string $fixed): ?SecurityPatch
    {
        return PatchRules::patch($ecosystem, $name, $version, $fixed);
    }

    public static function compare(string $a, string $b): int
    {
        return PatchRules::compare($a, $b);
    }

    /**
     * The app and its workers and crons in the app's environment, by id.
     *
     * @return array<int, ServiceInstance>
     */
    private function instances(ServiceInstance $app): array
    {
        $children = ServiceInstance::query()
            ->where('environment_id', $app->environment_id)
            ->whereIn('service_id', Service::query()->select('id')->where('parent_service_id', $app->service_id))
            ->get();

        $out = [$app->id => $app];

        foreach ($children as $child) {
            $out[$child->id] = $child;
        }

        return $out;
    }

    /**
     * The patches the live build applied.
     *
     * @return list<SecurityPatch>
     */
    private function carried(?Deployment $live): array
    {
        if (! $live instanceof Deployment) {
            return [];
        }

        $out = [];

        foreach ($live->securityPatchResults() as $result) {
            if ($result->status === PatchOutcome::Applied) {
                $out[] = $result->patch();
            }
        }

        return $out;
    }

    /**
     * The app whose build carries a finding's instance's patches: the app
     * itself, or the app a worker or cron runs on.
     */
    public static function appOf(ServiceInstance $instance): ?ServiceInstance
    {
        $instance->loadMissing('service');

        return match ($instance->service->kind) {
            ServiceKind::App => $instance,
            ServiceKind::Worker, ServiceKind::Cron => $instance->service->parent_service_id === null ? null : ServiceInstance::query()
                ->where('environment_id', $instance->environment_id)
                ->where('service_id', $instance->service->parent_service_id)
                ->first(),
            default => null,
        };
    }
}
