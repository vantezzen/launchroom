<?php

declare(strict_types=1);

namespace App\Models\Imports;

use App\Contracts\Crypto\SealedRow;
use App\Enums\Imports\ImportSourceKind;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasSealedSecret;
use App\Models\User;
use Database\Factories\ImportSourceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * A platform the team imports from (D134, docs/25 §2.1). Its token reads
 * every secret of the old platform, so it is envelope encrypted (R13, R50),
 * only owners and admins use it, it is never sent to a server and it is
 * deleted when the run finishes unless the user keeps the source.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property ImportSourceKind $kind
 * @property string $label
 * @property string|null $base_url
 * @property string|null $account
 * @property string|null $scope
 * @property string $wrapped_dek
 * @property string $kek_id
 * @property string|null $token
 * @property bool $allow_private_network
 * @property bool $keep
 * @property Carbon|null $verified_at
 * @property Carbon|null $expires_at
 * @property string|null $last_error
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $creator
 * @property-read Collection<int, ImportRun> $runs
 */
#[Fillable(['team_id', 'kind', 'label', 'base_url', 'account', 'scope', 'allow_private_network', 'keep', 'created_by'])]
#[Hidden(['wrapped_dek', 'kek_id', 'token'])]
#[UseFactory(ImportSourceFactory::class)]
final class ImportSource extends Model implements SealedRow
{
    use BelongsToTeam;

    /** @use HasFactory<ImportSourceFactory> */
    use HasFactory;

    use HasPublicId;
    use HasSealedSecret;

    public static function publicIdPrefix(): string
    {
        return 'isr';
    }

    /** The token is still stored (deleted when the run that used it ended). */
    public function hasToken(): bool
    {
        return is_string($this->token) && $this->token !== '';
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<ImportRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(ImportRun::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ImportSourceKind::class,
            'allow_private_network' => 'boolean',
            'keep' => 'boolean',
            'verified_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function sealWrapContext(): string
    {
        return 'import_source:'.$this->public_id;
    }

    public function sealAssociatedData(string $column): string
    {
        return match ($column) {
            'token' => "import_source|{$this->team_id}|{$this->public_id}|token",
            default => throw new InvalidArgumentException("{$column} is not a sealed column."),
        };
    }
}
