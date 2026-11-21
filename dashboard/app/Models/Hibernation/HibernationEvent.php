<?php

declare(strict_types=1);

namespace App\Models\Hibernation;

use App\Enums\Hibernation\HibernationEventKind;
use App\Enums\Hibernation\HibernationTrigger;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Environment;
use App\Models\Server;
use App\Models\ServiceInstance;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What happened to a hibernation group (Report.hibernationEvents, docs/24
 * §12): stored once per (server, seq), kept 30 days.
 *
 * @property int $id
 * @property int $server_id
 * @property int $seq
 * @property string $key
 * @property int $environment_id
 * @property int|null $service_instance_id
 * @property HibernationEventKind $kind
 * @property HibernationTrigger $trigger
 * @property CarbonInterface $at
 * @property int|null $duration_ms
 * @property int|null $freed_mb
 * @property int|null $need_mb
 * @property int|null $available_mb
 * @property string|null $workload_id
 * @property string|null $message
 * @property-read Server $server
 * @property-read Environment $environment
 * @property-read ServiceInstance|null $serviceInstance
 */
#[Fillable(['team_id', 'server_id', 'seq', 'key', 'environment_id', 'service_instance_id', 'kind', 'trigger', 'at', 'duration_ms', 'freed_mb', 'need_mb', 'available_mb', 'workload_id', 'message'])]
#[Table(name: 'hibernation_events')]
#[WithoutTimestamps]
final class HibernationEvent extends Model
{
    use BelongsToTeam;

    public const int RETENTION_DAYS = 30;

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<Environment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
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
            'seq' => 'integer',
            'kind' => HibernationEventKind::class,
            'trigger' => HibernationTrigger::class,
            'at' => 'datetime',
            'duration_ms' => 'integer',
            'freed_mb' => 'integer',
            'need_mb' => 'integer',
            'available_mb' => 'integer',
        ];
    }
}
