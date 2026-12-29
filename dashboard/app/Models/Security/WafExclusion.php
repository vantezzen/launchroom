<?php

declare(strict_types=1);

namespace App\Models\Security;

use App\Enums\Security\WafExclusionOrigin;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Support\Protocol\Limits;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A firewall exception of a service instance (docs/22 §6.4): one CRS rule
 * skipped, optionally below a path prefix and for one part of the request;
 * or, without a rule, one exact address whose POST bodies aren't inspected.
 * Typed fields only; launchroomd renders the directive.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int $service_instance_id
 * @property int|null $rule_id null: the POST bodies of `path_prefix` aren't inspected (D190)
 * @property string|null $path_prefix
 * @property string|null $target
 * @property string|null $note
 * @property int|null $created_by
 * @property WafExclusionOrigin $origin added by a person, or brought by a template (D137)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ServiceInstance $serviceInstance
 * @property-read User|null $creator
 */
#[Fillable(['team_id', 'service_instance_id', 'rule_id', 'path_prefix', 'target', 'note', 'created_by', 'origin'])]
#[Table(name: 'waf_exclusions')]
final class WafExclusion extends Model
{
    use BelongsToTeam, HasPublicId;

    public const int MAX_PER_INSTANCE = 50;

    /** Addresses whose bodies aren't inspected, per instance. */
    public const int MAX_BODIES = Limits::WAF_UNINSPECTED_BODIES;

    /** @var array<string, mixed> */
    protected $attributes = ['origin' => 'manual'];

    public static function publicIdPrefix(): string
    {
        return 'wfx';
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
            'rule_id' => 'integer',
            'origin' => WafExclusionOrigin::class,
        ];
    }
}
