<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Imports\ImportSourceKind;
use App\Models\Imports\ImportSource;
use App\Models\Team;
use App\Services\Crypto\SealedColumns;
use App\Support\PublicId;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportSource>
 */
class ImportSourceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'kind' => ImportSourceKind::Dokploy,
            'label' => 'Dokploy',
            'base_url' => 'https://dokploy.example.com',
            'account' => 'example',
        ];
    }

    /**
     * Seals `$token` as the source's token before it is saved.
     */
    public function configure(): static
    {
        return $this->afterMaking(static function (ImportSource $source): void {
            $source->public_id ??= PublicId::generate(ImportSource::publicIdPrefix());
            $sealed = resolve(SealedColumns::class);
            $sealed->seal($source, 'token', 'test-token', $sealed->newKey($source));
        });
    }

    public function kind(ImportSourceKind $kind): static
    {
        return $this->state(['kind' => $kind, 'label' => $kind->label(), 'base_url' => $kind->selfHosted() ? 'https://'.$kind->value.'.example.com' : null]);
    }
}
