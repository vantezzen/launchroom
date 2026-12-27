<?php

declare(strict_types=1);

namespace App\Data\Databases;

use App\Data\Sessions\SessionCommandData;
use App\Enums\Databases\MaintenanceAction;
use Spatie\LaravelData\Data;

/**
 * POST …/maintenance (D169): measure the tables, clean up (all tables or
 * one) or give one table's space back to the disk.
 */
final class StartDatabaseMaintenanceInput extends Data
{
    public function __construct(
        public MaintenanceAction $action,
        public ?string $schema = null,
        public ?string $table = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'schema' => ['nullable', 'required_with:table', 'string', 'regex:'.SessionCommandData::IDENTIFIER],
            'table' => ['nullable', 'required_if:action,vacuum_full', 'prohibited_if:action,inspect', 'string', 'regex:'.SessionCommandData::IDENTIFIER],
        ];
    }
}
