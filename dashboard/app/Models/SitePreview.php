<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SitePreviewSource;
use App\Models\Concerns\BelongsToTeam;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The picture of a deployment's home page (D166, docs/08 §13, docs/09
 * R63): a capture, else the page's og:image, else its icon and title.
 * Files are on the private disk (App\Services\Previews\SitePreviewStore)
 * and served after `view` on the deployment.
 *
 * @property int $id
 * @property int $deployment_id
 * @property int $team_id
 * @property string $host the domain the picture was taken of
 * @property SitePreviewSource|null $source null: nothing found (yet)
 * @property int|null $capture_task_id the screenshot task
 * @property string|null $skip_reason why there is no capture (ScreenshotResult reasons, `off`, `no_server`, `protected`, `sign_in`)
 * @property string|null $image_path
 * @property string|null $image_type webp|png|jpeg
 * @property string|null $image_version content hash
 * @property int|null $width
 * @property int|null $height
 * @property string|null $icon_path
 * @property string|null $icon_type png|webp|svg
 * @property string|null $icon_version
 * @property string|null $title plain text
 * @property string|null $final_url where the page ended up
 * @property Carbon $requested_at
 * @property Carbon|null $finished_at null while the capture or the fallback runs
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Deployment $deployment
 */
#[Table(name: 'site_previews')]
#[Fillable(['deployment_id', 'team_id', 'host', 'requested_at'])]
final class SitePreview extends Model
{
    use BelongsToTeam;

    /** @return BelongsTo<Deployment, $this> */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }

    public function isFinished(): bool
    {
        return $this->finished_at !== null;
    }

    protected function casts(): array
    {
        return [
            'source' => SitePreviewSource::class,
            'requested_at' => 'datetime',
            'finished_at' => 'datetime',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }
}
