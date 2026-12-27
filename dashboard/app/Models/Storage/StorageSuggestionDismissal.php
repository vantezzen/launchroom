<?php

declare(strict_types=1);

namespace App\Models\Storage;

use App\Models\Concerns\BelongsToTeam;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Someone doesn't want the storage suggestion of a service (D170). It holds
 * how things were then, so the suggestion returns once they are clearly
 * worse (App\Queries\Storage\CrowdedDisks).
 *
 * @property int $id
 * @property int $team_id
 * @property int $service_instance_id
 * @property int $server_id where the data was
 * @property int|null $storage_id null: the server's built-in disk
 * @property int $data_bytes
 * @property int $total_bytes of the disk
 * @property int $free_bytes of the disk
 * @property int|null $dismissed_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['team_id', 'service_instance_id', 'server_id', 'storage_id', 'data_bytes', 'total_bytes', 'free_bytes', 'dismissed_by'])]
final class StorageSuggestionDismissal extends Model
{
    use BelongsToTeam;
}
