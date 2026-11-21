<?php

declare(strict_types=1);

namespace App\Services\Hibernation;

use App\Data\Hibernation\HibernationEligibilityData;
use App\Data\Hibernation\HibernationRecommendationData;
use App\Enums\DeploymentStatus;
use App\Enums\EnvironmentKind;
use App\Enums\Hibernation\HibernationMode;
use App\Models\Deployment;
use App\Models\ServiceInstance;
use App\Support\Hibernation\FreedMemory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Whether to suggest hibernation for a service (docs/24 §13.6): a lasting
 * service with hibernation off and nothing blocking it, live through
 * launchroom for at least 7 days, at most 100 requests in those 7 days,
 * using 50 MB or more on average, and not dismissed in the last 90 days.
 */
final class HibernationRecommendation
{
    public const int MAX_REQUESTS = 100;

    public const int MIN_MEMORY_MB = 50;

    public const int MIN_AGE_DAYS = 7;

    public const int DISMISSED_DAYS = 90;

    public function for(ServiceInstance $instance, HibernationEligibilityData $check): ?HibernationRecommendationData
    {
        if (! $check->offered || $instance->environment->kind === EnvironmentKind::Preview || $instance->hibernationMode() !== HibernationMode::Off
            || ! $check->allows(HibernationMode::WakeScreen) || $instance->active_deployment_id === null) {
            return null;
        }

        if ($instance->hibernation_recommendation_dismissed_at?->greaterThan(now()->subDays(self::DISMISSED_DAYS)) === true) {
            return null;
        }

        $since = now()->subDays(self::MIN_AGE_DAYS);
        $first = Deployment::query()
            ->where('service_instance_id', $instance->id)
            ->whereNotNull('finished_at')
            ->whereIn('status', [DeploymentStatus::Active->value, DeploymentStatus::Superseded->value])
            ->min('finished_at');

        if (! is_string($first) || CarbonImmutable::parse($first)->greaterThan($since)) {
            return null;
        }

        $requests = (int) DB::table('request_metric_samples')
            ->where('service_instance_id', $instance->id)
            ->where('resolution', 10)
            ->where('at', '>=', $since)
            ->sum('requests');

        if ($requests > self::MAX_REQUESTS) {
            return null;
        }

        $memory = DB::query()
            ->fromSub(DB::table('workload_metric_samples')
                ->where('service_instance_id', $instance->id)
                ->where('resolution', 10)
                ->where('at', '>=', $since)
                ->whereNotNull('mem_mb')
                ->groupBy('at')
                ->selectRaw('sum(mem_mb) as total'), 'per_bucket')
            ->avg('total');
        $memoryMb = is_numeric($memory) ? (int) round((float) $memory) : 0;

        if ($memoryMb < self::MIN_MEMORY_MB) {
            return null;
        }

        $name = $instance->service->name;
        $traffic = match ($requests) {
            0 => "{$name} had no requests in the last 7 days.",
            1 => "{$name} had 1 request in the last 7 days.",
            default => "{$name} had {$requests} requests in the last 7 days.",
        };

        return new HibernationRecommendationData(
            text: "{$traffic} Hibernation would free ".FreedMemory::text($memoryMb).'.',
            requests: $requests,
            freedMb: $memoryMb,
        );
    }
}
