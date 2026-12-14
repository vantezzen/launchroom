<?php

declare(strict_types=1);

namespace App\Models\Buckets;

use App\Enums\Buckets\BucketStandbyStatus;
use App\Enums\Contracts\HasTransitionTable;
use App\Events\CanvasChanged;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Support\PublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A Bucket service's standby copy on another server (D160, docs/14 §17):
 * a second versitygw workload of the instance (`workload_id`, published on
 * that server's mesh address at `mesh_port`) that mounts the bucket's own
 * volume id there. The primary's server keeps it in sync and reports
 * through Report.bucketMirrors (the counters below). Nothing secret: the
 * copy runs with the instance's own env.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int $service_instance_id
 * @property int $server_id where the copy lives
 * @property string $workload_id the copy's workload (`wl_`), new whenever the server changes
 * @property int|null $mesh_port
 * @property BucketStandbyStatus $status
 * @property bool $reclaim the next pass first copies files only the copy holds to the primary (after a failover)
 * @property int|null $approved_deletes deletions on the copy the user confirmed past the guard
 * @property Carbon|null $approved_at
 * @property Carbon|null $last_pass_at
 * @property Carbon|null $last_synced_at start of the last complete pass: the copy holds everything from before it
 * @property int $objects
 * @property int $bytes
 * @property int $objects_behind
 * @property int $bytes_behind
 * @property int $pending_deletes
 * @property Carbon|null $guard_since the delete guard holds deletions back since
 * @property string|null $error
 * @property Carbon|null $error_since
 * @property Carbon|null $reported_at
 * @property Carbon|null $failed_over_at
 * @property int|null $failed_over_from_server_id
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ServiceInstance $serviceInstance
 * @property-read Server $server
 * @property-read Server|null $failedOverFrom
 */
#[Fillable(['team_id', 'service_instance_id', 'server_id', 'workload_id', 'created_by'])]
#[Table(name: 'bucket_standbys')]
final class BucketStandby extends Model
{
    use BelongsToTeam, HasPublicId;

    /** @use HasStatusTransitions<BucketStandbyStatus> */
    use HasStatusTransitions;

    /** The pause between two passes (NodeState.bucketMirrors[].interval). */
    public const string INTERVAL = '1m';

    /** Behind this long, the copy alerts (`bucket_copy`). */
    public const int BEHIND_ALERT_MINUTES = 30;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'copying',
        'reclaim' => false,
        'objects' => 0,
        'bytes' => 0,
        'objects_behind' => 0,
        'bytes_behind' => 0,
        'pending_deletes' => 0,
    ];

    public static function publicIdPrefix(): string
    {
        return 'bcp';
    }

    public static function newWorkloadId(): string
    {
        return PublicId::generate('wl');
    }

    protected function transitioned(HasTransitionTable $from, HasTransitionTable $to): void
    {
        $this->loadMissing('serviceInstance.environment');
        event(new CanvasChanged($this->serviceInstance->environment->public_id));
    }

    /**
     * @return BelongsTo<ServiceInstance, $this>
     */
    public function serviceInstance(): BelongsTo
    {
        return $this->belongsTo(ServiceInstance::class);
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function failedOverFrom(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'failed_over_from_server_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BucketStandbyStatus::class,
            'mesh_port' => 'integer',
            'reclaim' => 'boolean',
            'approved_deletes' => 'integer',
            'approved_at' => 'datetime',
            'last_pass_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'objects' => 'integer',
            'bytes' => 'integer',
            'objects_behind' => 'integer',
            'bytes_behind' => 'integer',
            'pending_deletes' => 'integer',
            'guard_since' => 'datetime',
            'error_since' => 'datetime',
            'reported_at' => 'datetime',
            'failed_over_at' => 'datetime',
        ];
    }
}
