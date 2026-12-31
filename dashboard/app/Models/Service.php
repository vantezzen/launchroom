<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\ServiceSourceCast;
use App\Contracts\Git\GitAccount;
use App\Data\Blueprints\BlueprintOrigin;
use App\Data\Services\ConnectionVariableData;
use App\Data\Services\ServiceSource;
use App\Enums\ServiceKind;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasDataColumns;
use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\LaravelData\DataCollection;

/**
 * A service's identity, shared by all environments (docs/06 §1). Settings
 * live on its per-environment ServiceInstance.
 *
 * @property int $id
 * @property string $public_id
 * @property int $project_id
 * @property string $slug
 * @property string $name
 * @property ServiceKind $kind
 * @property int|null $parent_service_id
 * @property ServiceSource $source
 * @property string|null $icon
 * @property DataCollection<int, ConnectionVariableData>|null $connection_variables what a connection to it injects (D65), null: the default naming
 * @property BlueprintOrigin|null $imported_from where an import brought it from (D134)
 * @property string|null $from_template the catalog template it was added from (D166 "Site is live")
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 * @property-read Service|null $parent
 */
#[Fillable(['team_id', 'project_id', 'slug', 'name', 'kind', 'parent_service_id', 'source', 'icon'])]
final class Service extends Model
{
    use BelongsToTeam, HasDataColumns, HasPublicId;

    public static function publicIdPrefix(): string
    {
        return 'svc';
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_service_id');
    }

    /**
     * @return HasMany<ServiceInstance, $this>
     */
    public function instances(): HasMany
    {
        return $this->hasMany(ServiceInstance::class);
    }

    /**
     * @return HasMany<Variable, $this>
     */
    public function variables(): HasMany
    {
        return $this->hasMany(Variable::class);
    }

    /**
     * Services built from repository $repositoryId of $account (docs/09 R18:
     * matched by provider, account row and numeric repository id, never by
     * name), within the account's team.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function sourcedFrom(Builder $query, GitAccount $account, int $repositoryId): void
    {
        $query->where('team_id', $account->accountTeamId())
            ->whereRaw("source->>'type' = 'git'")
            ->whereRaw("COALESCE(source->>'provider', 'github') = ?", [$account->gitProvider()->value])
            ->whereRaw("(source->>'installationId')::bigint = ?", [$account->accountId()])
            ->whereRaw("(source->>'repositoryId')::bigint = ?", [$repositoryId]);
    }

    /**
     * Repository path segment of built images: lowercase (Docker requires it).
     */
    public function imageRepository(): string
    {
        return strtolower($this->public_id);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ServiceKind::class,
            'source' => ServiceSourceCast::class,
            'connection_variables' => DataCollection::class.':'.ConnectionVariableData::class,
            'imported_from' => BlueprintOrigin::class,
        ];
    }
}
