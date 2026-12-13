<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ServerRole;
use App\Enums\Servers\SideBySidePlatform;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A join token for one server (docs/03 §3, docs/09 R21): 256-bit, hashed,
 * single use, short-lived, bound to a team and roles.
 *
 * @property int $id
 * @property string $public_id
 * @property string $token_hash
 * @property Collection<int, ServerRole> $roles
 * @property string|null $name
 * @property string|null $machine
 * @property bool $is_control_plane
 * @property int|null $created_by
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property int|null $server_id
 * @property SideBySidePlatform|null $side_by_side the server starts beside this platform's proxy, in standby (D141)
 * @property bool $public_entry "Put a public server in front" (D151): the server takes the edge role of the team's servers behind NAT once reachable
 * @property bool $shared_edge an instance owner added it in front of the control plane: admitted to the certificate storage on enrollment (D151)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Server|null $server
 */
#[Fillable(['team_id', 'token_hash', 'roles', 'name', 'machine', 'is_control_plane', 'created_by', 'expires_at', 'side_by_side', 'public_entry', 'shared_edge'])]
#[Hidden(['token_hash'])]
final class ServerEnrollment extends Model
{
    use BelongsToTeam, HasPublicId;

    public static function publicIdPrefix(): string
    {
        return 'enr';
    }

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'roles' => AsEnumCollection::of(ServerRole::class),
            'is_control_plane' => 'boolean',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'side_by_side' => SideBySidePlatform::class,
            'public_entry' => 'boolean',
            'shared_edge' => 'boolean',
        ];
    }
}
