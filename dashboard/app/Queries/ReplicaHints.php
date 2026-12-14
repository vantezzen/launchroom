<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Api\ApiReplicaHintData;
use App\Data\Scaling\ReplicaHintData;
use App\Data\Scaling\ReplicaHintFinding;
use App\Models\Environment;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Support\Scaling\ReplicaHint;
use Illuminate\Support\Facades\Gate;

/**
 * The CPU-bound insights to show (D153, docs/15 §2.5): a stored finding
 * that wasn't dismissed in the last 30 days, of a running service whose
 * replicas weren't changed since (a staged or applied change answers it).
 */
final readonly class ReplicaHints
{
    public function for(ServiceInstance $instance, User $user): ?ReplicaHintData
    {
        $text = $this->text($instance);

        if ($text === null) {
            return null;
        }

        /** @var ReplicaHintFinding $finding */
        $finding = $instance->replica_hint;

        return new ReplicaHintData(
            serviceId: $instance->service->public_id,
            serviceName: $instance->service->name,
            title: $text['title'],
            detail: $text['detail'],
            replicas: $finding->replicas,
            since: $finding->since,
            canAct: Gate::forUser($user)->allows('update', $instance),
        );
    }

    /** The public API's view (docs/16): the same words, no actions. */
    public function forApi(ServiceInstance $instance): ?ApiReplicaHintData
    {
        $text = $this->text($instance);

        if ($text === null) {
            return null;
        }

        /** @var ReplicaHintFinding $finding */
        $finding = $instance->replica_hint;

        return new ApiReplicaHintData($text['title'], $text['detail'], $finding->replicas, $finding->since);
    }

    /**
     * @return array{title: string, detail: string}|null
     */
    private function text(ServiceInstance $instance): ?array
    {
        if (! self::visible($instance)) {
            return null;
        }

        /** @var ReplicaHintFinding $finding */
        $finding = $instance->replica_hint;
        $instance->loadMissing('service');
        $name = $instance->service->name;
        $p95 = static fn (float $ms): string => $ms >= 1000 ? number_format($ms / 1000, 1).' s' : ((int) round($ms)).' ms';
        $usage = $finding->replicas === 1
            ? "Its replica used {$finding->cpuPct}% of its CPU"
            : "Its {$finding->replicas} replicas used {$finding->cpuPct}% of their CPU";

        return [
            'title' => "{$name} could use another replica",
            'detail' => "{$usage} over the last hour, and slow requests went from {$p95($finding->p95QuietMs)} to {$p95($finding->p95BusyMs)} as traffic rose. Another replica fits on {$finding->server}.",
        ];
    }

    /**
     * The environment's visible insights, by service name.
     *
     * @return list<ReplicaHintData>
     */
    public function inEnvironment(Environment $environment, User $user): array
    {
        $hints = [];
        $instances = $environment->serviceInstances()
            ->whereNull('removed_at')
            ->whereNotNull('replica_hint')
            ->with('service')
            ->get();

        foreach ($instances as $instance) {
            $hint = $this->for($instance, $user);

            if ($hint instanceof ReplicaHintData) {
                $hints[] = $hint;
            }
        }

        usort($hints, static fn (ReplicaHintData $a, ReplicaHintData $b): int => strcmp($a->serviceName, $b->serviceName));

        return $hints;
    }

    public static function visible(ServiceInstance $instance): bool
    {
        $finding = $instance->replica_hint;

        return $finding instanceof ReplicaHintFinding
            && $instance->removed_at === null
            && $instance->stopped_at === null
            && $instance->scaling->replicas === $finding->replicas
            && $instance->replica_hint_dismissed_at?->greaterThan(now()->subDays(ReplicaHint::DISMISSED_DAYS)) !== true;
    }
}
