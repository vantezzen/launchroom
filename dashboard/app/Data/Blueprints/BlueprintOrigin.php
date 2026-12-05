<?php

declare(strict_types=1);

namespace App\Data\Blueprints;

use App\Enums\Imports\ImportSourceKind;
use Spatie\LaravelData\Data;

/**
 * Where an imported service came from (D134): the platform, the account or
 * panel it was read from, the source project and the service's own ref.
 * Stored on the created service as `services.imported_from`, so a later
 * import of the same source sees it (docs/25 §3.4) and the service can say
 * "Imported from Dokploy".
 */
final class BlueprintOrigin extends Data
{
    public function __construct(
        public ImportSourceKind $source,
        public string $project,
        public string $ref,
        /** The account, team or panel address it was read from. */
        public ?string $scope = null,
    ) {}
}
