<?php

declare(strict_types=1);

namespace App\Models\Moves;

use App\Data\Moves\ServerMoveOptionsData;
use App\Data\Moves\StartedMovePlanData;
use App\Enums\Contracts\HasTransitionTable;
use App\Enums\Moves\ServerMoveScope;
use App\Enums\Moves\ServerMoveStatus;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasDataColumns;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A planned move of everything on a server (the source, still online) to
 * another server of the team (docs/14 §13, D56). While it is open the
 * source drains: the scheduler places nothing new there except services
 * still pinned to it by their volumes.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int $source_server_id
 * @property int $target_server_id
 * @property bool $control_plane the workload half of Settings → Move launchroom
 * @property ServerMoveStatus $status
 * @property ServerMoveOptionsData $options
 * @property StartedMovePlanData $plan what the plan said when it started (platforms, DNS records, estimates)
 * @property bool $edge_added the target got the edge role for this move
 * @property ServerMoveScope $scope
 * @property int|null $parent_id the server move that brings this disk along
 * @property int|null $storage_id the disk that moves
 * @property int|null $release_version the source's first desired state without the data; while set it stays without it
 * @property CarbonImmutable|null $released_at the source uses the data no more
 * @property CarbonImmutable|null $found_at the target sees the disk
 * @property CarbonImmutable|null $returning_at cancelled after the target may have marked the disk as its own
 * @property int|null $storage_task_id the take-over of the disk
 * @property CarbonImmutable|null $takeover_confirmed_at a person said the source is off, or the disk detached from it
 * @property int|null $takeover_confirmed_by
 * @property string|null $error
 * @property int|null $created_by
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Server $source
 * @property-read Server $target
 * @property-read User|null $creator
 * @property-read Storage|null $storage
 * @property-read DaemonTask|null $storageTask
 * @property-read Collection<int, ServerMove> $children
 * @property-read Collection<int, ServerMoveItem> $items
 */
#[Fillable(['team_id', 'source_server_id', 'target_server_id', 'control_plane', 'options', 'plan', 'edge_added', 'created_by', 'scope', 'parent_id', 'storage_id'])]
final class ServerMove extends Model
{
    use BelongsToTeam, HasDataColumns, HasPublicId;

    /** @use HasStatusTransitions<ServerMoveStatus> */
    use HasStatusTransitions;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'running',
        'options' => '{}',
        'plan' => '{}',
        'control_plane' => false,
        'edge_added' => false,
        'scope' => 'server',
    ];

    public static function publicIdPrefix(): string
    {
        return 'smv';
    }

    /**
     * @param  ServerMoveStatus  $from
     * @param  ServerMoveStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        if ($to === ServerMoveStatus::Ready) {
            $this->forceFill(['ready_at' => now()]);
        }

        if ($to === ServerMoveStatus::Running) {
            $this->forceFill(['ready_at' => null]);
        }

        if ($to->isTerminal()) {
            $this->forceFill(['finished_at' => now()]);
        }

        if ($note !== null) {
            $this->error = $note;
        }
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function advancing(Builder $query): void
    {
        $query->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::advancing()));
    }

    /**
     * Moves that empty a server. The others leave everything else on their
     * source alone, so it doesn't drain.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function wholeServer(Builder $query): void
    {
        $query->where('scope', ServerMoveScope::Server->value);
    }

    /**
     * Moves whose source gave up the data and doesn't have it back.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function releasing(Builder $query, int $serverId): void
    {
        $query->where('source_server_id', $serverId)
            ->where('scope', '!=', ServerMoveScope::Server->value)
            ->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::open()))
            ->whereNotNull('release_version');
    }

    /** The target has the data in the records: from here only a new move goes back. */
    public function isSwitched(): bool
    {
        return $this->scope !== ServerMoveScope::Server && $this->items->contains(static fn (ServerMoveItem $item): bool => $item->cutover_at !== null);
    }

    public function backupFirst(): bool
    {
        return $this->options->backupFirst;
    }

    public function acceptsImages(): bool
    {
        return $this->options->acceptImages;
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'source_server_id');
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function target(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'target_server_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<Storage, $this>
     */
    public function storage(): BelongsTo
    {
        return $this->belongsTo(Storage::class);
    }

    /**
     * @return BelongsTo<DaemonTask, $this>
     */
    public function storageTask(): BelongsTo
    {
        return $this->belongsTo(DaemonTask::class, 'storage_task_id');
    }

    /**
     * Disks this move brings along.
     *
     * @return HasMany<ServerMove, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return HasMany<ServerMoveItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ServerMoveItem::class)->orderBy('position');
    }

    /**
     * Message of an item whose service is stopped (by the move or the Stop
     * action); `$with` names the processes stopped with it.
     */
    public function stoppedItemMessage(string $with = ''): string
    {
        return ($with === '' ? 'Stopped.' : "Stopped with {$with}.")." It stays stopped until you start it from its page; it then starts on {$this->target->name}.";
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ServerMoveStatus::class,
            'control_plane' => 'boolean',
            'options' => ServerMoveOptionsData::class,
            'plan' => StartedMovePlanData::class,
            'edge_added' => 'boolean',
            'scope' => ServerMoveScope::class,
            'release_version' => 'integer',
            'released_at' => 'datetime',
            'found_at' => 'datetime',
            'returning_at' => 'datetime',
            'takeover_confirmed_at' => 'datetime',
            'ready_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
