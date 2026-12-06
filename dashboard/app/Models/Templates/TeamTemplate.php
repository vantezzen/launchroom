<?php

declare(strict_types=1);

namespace App\Models\Templates;

use App\Enums\Templates\TeamTemplateSource;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\User;
use App\Support\Templates\TeamTemplateCheck;
use Database\Factories\TeamTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A team's own template (D136, docs/17 §3.6): a `launchroom.template/v1`
 * file in exactly the format of launchroom's templates, stored as it was
 * added and compiled by the same strict compiler whenever it is read, so it
 * can do nothing a built-in template can't. Templates hold no secrets
 * (generated values are expressions), so the content is plain text.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property string $slug the file's `id`
 * @property string $name
 * @property TeamTemplateSource $source
 * @property string|null $source_url
 * @property string $content
 * @property string $content_sha256
 * @property Carbon|null $fetched_at
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['team_id', 'slug', 'name', 'source', 'source_url', 'content', 'content_sha256', 'fetched_at', 'created_by', 'updated_by'])]
#[UseFactory(TeamTemplateFactory::class)]
final class TeamTemplate extends Model
{
    use BelongsToTeam;

    /** @use HasFactory<TeamTemplateFactory> */
    use HasFactory;

    use HasPublicId;

    /** Templates per team: a shelf of the team's own apps, not a mirror of a catalog. */
    public const int MAX_PER_TEAM = 50;

    public const int MAX_BYTES = TeamTemplateCheck::MAX_BYTES;

    public static function publicIdPrefix(): string
    {
        return 'tpl';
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
            'source' => TeamTemplateSource::class,
            'fetched_at' => 'datetime',
        ];
    }
}
