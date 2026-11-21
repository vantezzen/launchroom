<?php

declare(strict_types=1);

namespace App\Models\Hibernation;

use App\Enums\Hibernation\StartSampleSource;
use App\Models\ServiceInstance;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How long one container took from start to ready (docs/24 §3.4): from its
 * `started` event to its first `health_passing`, or a wake's duration. The
 * 20 newest per instance are kept; hibernation's eligibility reads the last 5.
 *
 * @property int $id
 * @property int $service_instance_id
 * @property string $workload_id
 * @property CarbonInterface $started_at
 * @property int $ready_ms
 * @property StartSampleSource $source
 * @property-read ServiceInstance $serviceInstance
 */
#[Fillable(['service_instance_id', 'workload_id', 'started_at', 'ready_ms', 'source'])]
#[Table(name: 'workload_start_samples')]
#[WithoutTimestamps]
final class WorkloadStartSample extends Model
{
    public const int KEEP = 20;

    public const int WINDOW = 5;

    /**
     * Drops all but the newest KEEP samples of an instance.
     */
    public static function keepNewest(int $instanceId): void
    {
        $keep = self::query()->where('service_instance_id', $instanceId)->latest('started_at')->limit(self::KEEP)->pluck('id')->all();

        self::query()->where('service_instance_id', $instanceId)->whereNotIn('id', $keep)->delete();
    }

    /**
     * @return BelongsTo<ServiceInstance, $this>
     */
    public function serviceInstance(): BelongsTo
    {
        return $this->belongsTo(ServiceInstance::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ready_ms' => 'integer',
            'source' => StartSampleSource::class,
        ];
    }
}
