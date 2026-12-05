<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Imports\ImportItemKind;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportRunItem>
 */
class ImportRunItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'import_run_id' => ImportRun::factory(),
            'team_id' => static fn (array $attributes): int => ImportRun::query()->whereKey($attributes['import_run_id'])->firstOrFail()->team_id,
            'kind' => ImportItemKind::Project,
            'key' => 'project-'.fake()->unique()->numberBetween(1, 99999),
            'project_key' => 'shop',
            'position' => 0,
            'step' => ImportItemKind::Project->firstStep(),
        ];
    }

    public function kind(ImportItemKind $kind): static
    {
        return $this->state(['kind' => $kind, 'step' => $kind->firstStep()]);
    }
}
