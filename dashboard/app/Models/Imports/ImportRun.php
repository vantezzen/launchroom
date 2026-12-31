<?php

declare(strict_types=1);

namespace App\Models\Imports;

use App\Contracts\Crypto\SealedRow;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\ImportPlan;
use App\Enums\Contracts\HasTransitionTable;
use App\Enums\Imports\ImportRunStatus;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasDataColumns;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasSealedSecret;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\ImportRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * One import (D134, docs/25 §5): what the source holds (`inventory`, and
 * every value in `vault`, both sealed under the run's own key, R50), what
 * the user chose, the plan frozen at the start, and its items. The sealed
 * columns are read and written only through App\Services\Imports\ImportVault.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int|null $import_source_id
 * @property string $source_kind
 * @property string $source_label
 * @property ImportRunStatus $status
 * @property string $wrapped_dek
 * @property string $kek_id
 * @property string|null $inventory
 * @property string|null $vault
 * @property string|null $checkpoint
 * @property array{phase?: string, done?: int, total?: int|null, failure?: string|null, missing?: list<array{scope: string, reason: string}>} $discovery progress, and why reading stopped
 * @property CarbonImmutable|null $resume_at
 * @property ImportChoices $choices
 * @property ImportPlan|null $plan
 * @property int $projects_total
 * @property int $projects_ready
 * @property int $bytes_expected
 * @property int $bytes_copied
 * @property string|null $error
 * @property int|null $started_by
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $purged_at
 * @property CarbonImmutable|null $advanced_at when the engine last moved it
 * @property CarbonImmutable|null $resumed_from the last move before a gap (a restart): "Picked up where it stopped at …"
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ImportSource|null $source
 * @property-read User|null $starter
 * @property-read Collection<int, ImportRunItem> $items
 */
#[Fillable(['team_id', 'import_source_id', 'source_kind', 'source_label', 'choices', 'started_by'])]
#[Hidden(['wrapped_dek', 'kek_id', 'inventory', 'vault', 'checkpoint'])]
#[UseFactory(ImportRunFactory::class)]
final class ImportRun extends Model implements SealedRow
{
    use BelongsToTeam, HasDataColumns;

    /** @use HasFactory<ImportRunFactory> */
    use HasFactory;

    use HasPublicId;
    use HasSealedSecret;

    /** @use HasStatusTransitions<ImportRunStatus> */
    use HasStatusTransitions;

    /** The sealed columns, each under `import_run|<team>|<public id>|<column>`. */
    public const array SEALED = ['inventory', 'vault', 'checkpoint'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'discovering',
        'discovery' => '{}',
        'choices' => '{}',
    ];

    public static function publicIdPrefix(): string
    {
        return 'irn';
    }

    /**
     * @param  ImportRunStatus  $from
     * @param  ImportRunStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        if ($to === ImportRunStatus::Running && $this->started_at === null) {
            $this->started_at = now()->toImmutable();
        }

        if ($to === ImportRunStatus::Running && $from === ImportRunStatus::FinishedWithIssues) {
            $this->finished_at = null;
        }

        if (in_array($to, [ImportRunStatus::Finished, ImportRunStatus::FinishedWithIssues, ImportRunStatus::Cancelled], true)) {
            $this->finished_at = now()->toImmutable();
        }

        $this->error = $note;
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function advancing(Builder $query): void
    {
        $query->whereIn('status', array_map(static fn (ImportRunStatus $status): string => $status->value, ImportRunStatus::advancing()));
    }

    /**
     * @return BelongsTo<ImportSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ImportSource::class, 'import_source_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /**
     * @return HasMany<ImportRunItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ImportRunItem::class)->orderBy('position');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ImportRunStatus::class,
            'discovery' => 'array',
            'resume_at' => 'immutable_datetime',
            'choices' => ImportChoices::class,
            'plan' => ImportPlan::class,
            'projects_total' => 'integer',
            'projects_ready' => 'integer',
            'bytes_expected' => 'integer',
            'bytes_copied' => 'integer',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'purged_at' => 'immutable_datetime',
            'advanced_at' => 'immutable_datetime',
            'resumed_from' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function sealWrapContext(): string
    {
        return 'import_run:'.$this->public_id;
    }

    public function sealAssociatedData(string $column): string
    {
        if (! in_array($column, self::SEALED, true)) {
            throw new InvalidArgumentException("{$column} is not a sealed column.");
        }

        return "import_run|{$this->team_id}|{$this->public_id}|{$column}";
    }
}
