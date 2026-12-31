<?php

declare(strict_types=1);

namespace App\Models\Dns;

use App\Contracts\Crypto\SealedRow;
use App\Data\Dns\DnsZoneData;
use App\Enums\DnsProvider;
use App\Models\Concerns\HasDataColumns;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasSealedSecret;
use App\Models\Team;
use App\Support\Hostname;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Spatie\LaravelData\DataCollection;

/**
 * A team's DNS provider token for Set up DNS (D156, docs/05 §5.1). Only the
 * dashboard uses it, to write A, AAAA and CNAME records of the team's own
 * domains after a confirmed diff. The token is envelope encrypted and only
 * ever decrypted by App\Services\Crypto\SealedColumns; it never reaches a
 * server, a task or a page.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property DnsProvider $provider
 * @property string $wrapped_dek
 * @property string $kek_id
 * @property string $token
 * @property DataCollection<int, DnsZoneData>|null $zones the zones the token can edit
 * @property Carbon|CarbonImmutable|null $verified_at
 * @property string|null $last_error
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 */
#[Fillable(['team_id', 'provider', 'created_by'])]
#[Hidden(['wrapped_dek', 'kek_id', 'token'])]
final class DnsConnection extends Model implements SealedRow
{
    use HasDataColumns, HasPublicId;
    use HasSealedSecret;

    public static function publicIdPrefix(): string
    {
        return 'dnc';
    }

    /**
     * @return list<DnsZoneData>
     */
    public function zoneList(): array
    {
        return $this->zones === null ? [] : array_values(array_filter($this->zones->all(), static fn (mixed $zone): bool => $zone instanceof DnsZoneData));
    }

    /**
     * The zone that holds $hostname among the ones the token can edit: the
     * longest matching name, so `shop.example.co.uk` finds `example.co.uk`
     * and a delegated `eu.example.com` wins over `example.com`.
     */
    public function zoneFor(string $hostname): ?DnsZoneData
    {
        $hostname = Hostname::normalize($hostname);
        $best = null;

        foreach ($this->zoneList() as $zone) {
            if (($hostname === $zone->name || str_ends_with($hostname, '.'.$zone->name)) && ($best === null || strlen($zone->name) > strlen($best->name))) {
                $best = $zone;
            }
        }

        return $best;
    }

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
            'provider' => DnsProvider::class,
            'zones' => DataCollection::class.':'.DnsZoneData::class,
            'verified_at' => 'datetime',
        ];
    }

    public function sealWrapContext(): string
    {
        return 'dns_connection:'.$this->public_id;
    }

    public function sealAssociatedData(string $column): string
    {
        return match ($column) {
            'token' => "dns_connection|{$this->team_id}|{$this->public_id}|token",
            default => throw new InvalidArgumentException("{$column} is not a sealed column."),
        };
    }
}
