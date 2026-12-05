<?php

declare(strict_types=1);

namespace App\Models\Alerts;

use App\Enums\Alerts\AlertDeliveryEvent;
use App\Enums\Alerts\AlertDeliveryStatus;
use App\Enums\Contracts\HasTransitionTable;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\Deployment;
use App\Models\Imports\ImportRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message to one channel (docs/15 §3.1). `public_id` is the webhook's
 * `X-Launchroom-Delivery` (stable across retries, so receivers can dedup).
 * `alert_id` is null for test messages and deploy news, which name their
 * `deployment_id` instead (D124).
 *
 * @property int $id
 * @property string $public_id
 * @property int|null $alert_id
 * @property int|null $deployment_id deploy news (D124): the deployment it is about
 * @property int|null $import_run_id import news (D134): the import it is about
 * @property int $channel_id
 * @property AlertDeliveryEvent $event
 * @property AlertDeliveryStatus $status
 * @property int $attempts
 * @property string|null $error
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Alert|null $alert
 * @property-read Deployment|null $deployment
 * @property-read ImportRun|null $importRun
 * @property-read AlertChannel $channel
 */
#[Fillable(['alert_id', 'deployment_id', 'import_run_id', 'channel_id', 'event'])]
final class AlertDelivery extends Model
{
    use HasPublicId;

    /** @use HasStatusTransitions<AlertDeliveryStatus> */
    use HasStatusTransitions;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'pending',
        'attempts' => 0,
    ];

    public static function publicIdPrefix(): string
    {
        return 'adl';
    }

    /**
     * @param  AlertDeliveryStatus  $from
     * @param  AlertDeliveryStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        $this->error = $note;

        if ($to === AlertDeliveryStatus::Sent) {
            $this->sent_at = now();
        }
    }

    /**
     * @return BelongsTo<Alert, $this>
     */
    public function alert(): BelongsTo
    {
        return $this->belongsTo(Alert::class);
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }

    /**
     * @return BelongsTo<ImportRun, $this>
     */
    public function importRun(): BelongsTo
    {
        return $this->belongsTo(ImportRun::class);
    }

    /**
     * @return BelongsTo<AlertChannel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(AlertChannel::class, 'channel_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event' => AlertDeliveryEvent::class,
            'status' => AlertDeliveryStatus::class,
            'attempts' => 'integer',
            'sent_at' => 'datetime',
        ];
    }
}
