<?php

declare(strict_types=1);

namespace App\Models\Recoveries;

use App\Enums\Recoveries\RecoveryKind;
use App\Enums\Recoveries\RecoveryStatus;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Server;
use App\Models\ServiceInstance;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A live container launchroom got running again by itself (D167, docs/08
 * §26): "web stopped responding at 03:12. Restarted, back in 8 seconds."
 * Written by App\Actions\Recoveries\TrackRecoveries from workload events,
 * read by App\Queries\RecoveryStories; kept RETENTION_DAYS.
 *
 * @property int $id
 * @property int $server_id
 * @property int $environment_id
 * @property int $service_instance_id
 * @property int|null $deployment_id
 * @property string $workload_id
 * @property RecoveryKind $kind
 * @property RecoveryStatus $status
 * @property string|null $cause what the exit meant ("ran out of memory"), crashes only
 * @property CarbonInterface $started_at when it stopped responding or crashed
 * @property CarbonInterface|null $restarted_at
 * @property CarbonInterface|null $recovered_at
 * @property CarbonInterface|null $updated_at
 * @property-read Server $server
 * @property-read Environment $environment
 * @property-read ServiceInstance $serviceInstance
 * @property-read Deployment|null $deployment
 */
#[Fillable(['team_id', 'server_id', 'environment_id', 'service_instance_id', 'deployment_id', 'workload_id', 'kind', 'cause', 'started_at', 'restarted_at', 'recovered_at'])]
#[Table(name: 'recoveries')]
final class Recovery extends Model
{
    use BelongsToTeam;

    /** @use HasStatusTransitions<RecoveryStatus> */
    use HasStatusTransitions;

    public const int RETENTION_DAYS = 30;

    /** A story counts once the container kept running this long after it recovered. */
    public const int SETTLE_SECONDS = 120;

    public const null CREATED_AT = null;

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
     * @return BelongsTo<Deployment, $this>
     */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }

    /**
     * Seconds from the restart (or the crash) until it ran again.
     */
    public function backAfterSeconds(): ?int
    {
        if (! $this->recovered_at instanceof CarbonInterface) {
            return null;
        }

        $from = $this->kind === RecoveryKind::Unresponsive && $this->restarted_at instanceof CarbonInterface ? $this->restarted_at : $this->started_at;

        return max(0, (int) round($this->recovered_at->getTimestamp() - $from->getTimestamp()));
    }

    protected function casts(): array
    {
        return [
            'kind' => RecoveryKind::class,
            'status' => RecoveryStatus::class,
            'started_at' => 'immutable_datetime',
            'restarted_at' => 'immutable_datetime',
            'recovered_at' => 'immutable_datetime',
        ];
    }
}
