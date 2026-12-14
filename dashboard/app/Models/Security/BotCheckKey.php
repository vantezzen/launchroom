<?php

declare(strict_types=1);

namespace App\Models\Security;

use App\Contracts\Crypto\SealedRow;
use App\Models\Concerns\HasSealedSecret;
use App\Models\Team;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * A team's bot check key (D158): AES-256, envelope encrypted (docs/09
 * R13). Every edge of the team signs and checks pass cookies with it; the
 * id is the key id in the cookie. Written only by
 * App\Actions\Security\ProvisionBotCheckKeys; it leaves the dashboard only
 * sealed to an edge of the team (IngressSecret purpose `bot_check`).
 *
 * @property int $id
 * @property int $team_id
 * @property string $ciphertext
 * @property string $wrapped_dek
 * @property string $kek_id
 * @property CarbonInterface $created_at
 * @property CarbonInterface|null $retired_at
 * @property-read Team $team
 */
#[Hidden(['ciphertext', 'wrapped_dek', 'kek_id'])]
#[WithoutIncrementing]
final class BotCheckKey extends Model implements SealedRow
{
    use HasSealedSecret;

    /** Largest key id (decimal uint32 in the IngressSecret). */
    public const int MAX_ID = 4294967295;

    public const ?string UPDATED_AT = null;

    protected $keyType = 'int';

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'retired_at' => 'datetime',
        ];
    }

    public function sealWrapContext(): string
    {
        return "bot_check_key:{$this->id}:{$this->team_id}";
    }

    public function sealAssociatedData(string $column): string
    {
        return match ($column) {
            'ciphertext' => "bot_check_key|{$this->id}|{$this->team_id}",
            default => throw new InvalidArgumentException("{$column} is not a sealed column."),
        };
    }
}
