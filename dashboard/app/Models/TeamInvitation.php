<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TeamRole;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $public_id
 * @property string $email
 * @property TeamRole $role
 * @property string $token_hash the mailed token; proves the address
 * @property string|null $link_token_hash the token of the link the inviter copies; proves nothing (docs/09 R10)
 * @property int|null $invited_by
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $inviter
 */
#[Fillable(['team_id', 'email', 'role', 'token_hash', 'link_token_hash', 'invited_by', 'expires_at'])]
#[Hidden(['token_hash', 'link_token_hash'])]
final class TeamInvitation extends Model
{
    public const string TOKEN_PREFIX = 'lr_inv_';

    use BelongsToTeam, HasPublicId;

    public static function publicIdPrefix(): string
    {
        return 'inv';
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function isPending(): bool
    {
        return $this->accepted_at === null && $this->expires_at->isFuture();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => TeamRole::class,
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }
}
