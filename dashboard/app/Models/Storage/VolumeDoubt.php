<?php

declare(strict_types=1);

namespace App\Models\Storage;

use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\Server;
use App\Models\Volume;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Data of a volume that a server has and a restored dashboard knows nothing
 * about (D170, docs/14 §19): the records may be older than the last move.
 * The service waits until someone says which data is current; the row goes
 * with the answer.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int $volume_id
 * @property int $server_id where the unknown data is
 * @property int|null $storage_id null: the server's built-in disk
 * @property string $docker_name
 * @property int|null $size_bytes
 * @property Carbon|null $created_at
 * @property-read Volume $volume
 * @property-read Server $server
 * @property-read Storage|null $storage
 */
#[Fillable(['team_id', 'volume_id', 'server_id', 'storage_id', 'docker_name', 'size_bytes'])]
final class VolumeDoubt extends Model
{
    use BelongsToTeam, HasPublicId;

    public static function publicIdPrefix(): string
    {
        return 'vdt';
    }

    /**
     * @return BelongsTo<Volume, $this>
     */
    public function volume(): BelongsTo
    {
        return $this->belongsTo(Volume::class);
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<Storage, $this>
     */
    public function storage(): BelongsTo
    {
        return $this->belongsTo(Storage::class);
    }
}
