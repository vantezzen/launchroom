<?php

declare(strict_types=1);

namespace App\Models\Buckets;

use App\Contracts\Crypto\SealedRow;
use App\Enums\Buckets\BucketBackingStatus;
use App\Enums\Buckets\StorageProvider;
use App\Enums\Contracts\HasTransitionTable;
use App\Events\CanvasChanged;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasSealedSecret;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\ServiceInstance;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * A Bucket service's files at an S3-compatible provider in one environment
 * (D150, docs/14 §16). The provider's keys are sealed under the row's own
 * data key (`secret`: {accessKeyId, secretAccessKey}) and only revealed by
 * App\Services\Crypto\SealedColumns to check the bucket, to write the
 * environment's variables and to seal a copy task. launchroom never backs
 * these files up: the provider keeps them.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int $service_instance_id
 * @property StorageProvider $provider
 * @property string $endpoint https://host[:port], checked by the address guard
 * @property string $region
 * @property bool $path_style
 * @property bool $allow_private_network an instance owner allowed a LAN or mesh endpoint (docs/09 R5)
 * @property array<string, string> $buckets bucket of the service => bucket at the provider
 * @property string|null $access_key_hint the access key's last four characters, for display
 * @property BucketBackingStatus $status
 * @property bool $previews_inherit previews use the provider too (opt-in; default: their own bucket on the server)
 * @property bool $copy_files the move copies the files (to the provider, or back)
 * @property list<int>|null $copy_task_ids object_copy tasks of the current copy, one per bucket
 * @property array<string, mixed>|null $copy_result objects and bytes the last copy moved or found present
 * @property string|null $wrapped_dek
 * @property string|null $kek_id
 * @property string|null $secret
 * @property Carbon|null $checked_at last successful read-only check
 * @property Carbon|null $activated_at
 * @property string|null $error
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ServiceInstance $serviceInstance
 * @property-read User|null $creator
 */
#[Fillable(['team_id', 'service_instance_id', 'provider', 'endpoint', 'region', 'path_style', 'allow_private_network', 'buckets', 'access_key_hint', 'previews_inherit', 'copy_files', 'created_by'])]
#[Hidden(['wrapped_dek', 'kek_id', 'secret'])]
final class BucketBacking extends Model implements SealedRow
{
    use BelongsToTeam, HasPublicId, HasSealedSecret;

    /** @use HasStatusTransitions<BucketBackingStatus> */
    use HasStatusTransitions;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'active',
        'buckets' => '{}',
    ];

    public static function publicIdPrefix(): string
    {
        return 'bkb';
    }

    /** The bucket at the provider for a bucket of the service (the same name unless mapped). */
    public function remoteBucket(string $name): string
    {
        return $this->buckets[$name] ?? $name;
    }

    /**
     * @param  BucketBackingStatus  $from
     * @param  BucketBackingStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        $this->error = in_array($to, [BucketBackingStatus::CopyFailed, BucketBackingStatus::ReturnFailed], true) ? $note : null;

        if ($to === BucketBackingStatus::Active && $from === BucketBackingStatus::Copying) {
            $this->forceFill(['activated_at' => now()]);
        }
    }

    protected function transitioned(HasTransitionTable $from, HasTransitionTable $to): void
    {
        $this->loadMissing('serviceInstance.environment');
        event(new CanvasChanged($this->serviceInstance->environment->public_id));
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
            'provider' => StorageProvider::class,
            'status' => BucketBackingStatus::class,
            'path_style' => 'boolean',
            'allow_private_network' => 'boolean',
            'buckets' => 'array',
            'previews_inherit' => 'boolean',
            'copy_files' => 'boolean',
            'copy_task_ids' => 'array',
            'copy_result' => 'array',
            'checked_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }

    public function sealWrapContext(): string
    {
        return 'bucket_backing:'.$this->public_id;
    }

    public function sealAssociatedData(string $column): string
    {
        return match ($column) {
            'secret' => "bucket_backing|{$this->team_id}|{$this->public_id}|secret",
            default => throw new InvalidArgumentException("{$column} is not a sealed column."),
        };
    }
}
