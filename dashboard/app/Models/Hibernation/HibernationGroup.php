<?php

declare(strict_types=1);

namespace App\Models\Hibernation;

use App\Data\Hibernation\HibernationWakeData;
use App\Enums\Hibernation\HibernationHold;
use App\Enums\Hibernation\HibernationState;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasDataColumns;
use App\Models\Environment;
use App\Models\Server;
use App\Models\ServiceInstance;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One hibernation group's runtime state on its server (docs/24 §12), replaced
 * from every report's snapshot by App\Actions\Hibernation\RecordHibernation.
 * `key` is the environment's public id (a preview group) or the service
 * instance's (one service of a lasting environment).
 *
 * @property int $id
 * @property int $server_id
 * @property string $key
 * @property int $environment_id
 * @property int|null $service_instance_id
 * @property HibernationState $state
 * @property CarbonInterface $since
 * @property bool $partial
 * @property CarbonInterface|null $last_activity_at
 * @property CarbonInterface|null $hibernates_at
 * @property HibernationHold|null $hold
 * @property int $freed_mb
 * @property HibernationWakeData|null $last_wake
 * @property CarbonInterface|null $updated_at
 * @property-read Server $server
 * @property-read Environment $environment
 * @property-read ServiceInstance|null $serviceInstance
 */
#[Fillable(['team_id', 'server_id', 'key', 'environment_id', 'service_instance_id', 'state', 'since', 'partial', 'last_activity_at', 'hibernates_at', 'hold', 'freed_mb', 'last_wake'])]
#[Table(name: 'hibernation_groups')]
final class HibernationGroup extends Model
{
    use BelongsToTeam, HasDataColumns;

    public const ?string CREATED_AT = null;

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

    public function isWholeEnvironment(): bool
    {
        return str_starts_with($this->key, 'env_');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => HibernationState::class,
            'since' => 'datetime',
            'partial' => 'boolean',
            'last_activity_at' => 'datetime',
            'hibernates_at' => 'datetime',
            'hold' => HibernationHold::class,
            'freed_mb' => 'integer',
            'last_wake' => HibernationWakeData::class,
        ];
    }
}
