<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Imports\ImportRunStatus;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\Team;
use App\Services\Crypto\SealedColumns;
use App\Support\PublicId;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportRun>
 */
class ImportRunFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'source_kind' => 'dokploy',
            'source_label' => 'Dokploy',
        ];
    }

    /**
     * Gives the run its data key before it is saved (the sealed columns
     * stay empty until ImportVault writes them).
     */
    public function configure(): static
    {
        return $this->afterMaking(static function (ImportRun $run): void {
            $run->public_id ??= PublicId::generate(ImportRun::publicIdPrefix());
            resolve(SealedColumns::class)->newKey($run);
        });
    }

    public function forSource(ImportSource $source): static
    {
        return $this->state(['team_id' => $source->team_id, 'import_source_id' => $source->id, 'source_kind' => $source->kind->value, 'source_label' => $source->label]);
    }

    /**
     * A run in $status. Set directly: factories create fixtures, they don't
     * model transitions.
     */
    public function status(ImportRunStatus $status): static
    {
        return $this->state(['status' => $status]);
    }
}
