<?php

declare(strict_types=1);

namespace App\Models\Mail;

use App\Contracts\Crypto\SealedRow;
use App\Data\External\ExternalCheckData;
use App\Enums\Mail\MailProvider;
use App\Models\Concerns\HasDataColumns;
use App\Models\Concerns\HasSealedSecret;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Settings → Email (D175), singleton id = 1. The row exists only while mail
 * is set up in the dashboard; it then wins over the `MAIL_*` values in
 * `.env`. Keys and passwords only exist envelope encrypted in `secrets`
 * (App\Services\Mail\InstanceMail opens them).
 *
 * @property int $id
 * @property MailProvider $provider
 * @property array<string, string> $settings the preset's non-secret fields
 * @property string|null $secrets
 * @property string|null $wrapped_dek
 * @property string|null $kek_id
 * @property string $from_address
 * @property string $from_name
 * @property ExternalCheckData|null $last_check
 * @property int|null $updated_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Hidden(['secrets', 'wrapped_dek', 'kek_id'])]
#[Table(name: 'mail_settings')]
#[WithoutIncrementing]
final class MailSettings extends Model implements SealedRow
{
    use HasDataColumns, HasSealedSecret;

    public const int ID = 1;

    /** Read every time: queue workers live for hours and must see a change with the next mail. */
    public static function active(): ?self
    {
        return self::query()->find(self::ID);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => MailProvider::class,
            'settings' => 'array',
            'last_check' => ExternalCheckData::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function sealWrapContext(): string
    {
        return 'mail_settings:'.$this->provider->value;
    }

    public function sealAssociatedData(string $column): string
    {
        return match ($column) {
            'secrets' => 'mail_settings|'.$this->provider->value.'|secrets',
            default => throw new InvalidArgumentException("{$column} is not a sealed column."),
        };
    }
}
