<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A deploy hook (D124, docs/16 §1.5): a URL that deploys one service in one
 * environment, for a headless CMS or a CI without the CLI. It acts as its
 * own robot (docs/16 §1.4), so deployments and the audit log name it. Only
 * the SHA-256 of its secret is stored; the URL is shown once.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int $service_instance_id
 * @property int $robot_user_id
 * @property string $name
 * @property string $secret_hash
 * @property string $hint "lr_hook_…a1b2"
 * @property int|null $created_by
 * @property CarbonImmutable|null $last_used_at
 * @property string|null $last_used_ip
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Team $team
 * @property-read ServiceInstance $serviceInstance
 * @property-read User $robot
 * @property-read User|null $creator
 */
#[Fillable(['team_id', 'service_instance_id', 'robot_user_id', 'name', 'secret_hash', 'hint', 'created_by'])]
#[Hidden(['secret_hash'])]
final class DeployHook extends Model
{
    use BelongsToTeam, HasPublicId;

    public const string SECRET_PREFIX = 'lr_hook_';

    public static function publicIdPrefix(): string
    {
        return 'dhk';
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** Constant-time check of a presented secret (fail closed on anything else). */
    public function matches(string $secret): bool
    {
        return str_starts_with($secret, self::SECRET_PREFIX) && hash_equals($this->secret_hash, self::hash($secret));
    }

    /**
     * @return BelongsTo<ServiceInstance, $this>
     */
    public function serviceInstance(): BelongsTo
    {
        return $this->belongsTo(ServiceInstance::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function robot(): BelongsTo
    {
        return $this->belongsTo(User::class, 'robot_user_id');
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
            'last_used_at' => 'datetime',
        ];
    }
}
