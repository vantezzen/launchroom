<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Enums\Imports\ImportSourceKind;
use Spatie\LaravelData\Data;

/**
 * Props of `imports/new` (docs/25 §6.3, steps Source and Connect).
 * `?source=<kind>` preselects a tile.
 */
final class ImportNewPageData extends Data
{
    /**
     * @param  list<ImportSourceOptionData>  $options  every platform, in tile order
     * @param  list<ImportSourceData>  $sources  sources kept connected: a new import starts from them without a token
     * @param  list<ImportDockerHostData>  $dockerHosts
     */
    public function __construct(
        public string $teamId,
        public array $options,
        public ?ImportSourceKind $selected,
        public array $sources,
        /** Owners may let a panel on a private address be reached (R5 LAN override). */
        public bool $canAllowPrivateNetwork,
        /** The team has a server that runs apps; without one an import can be planned but not started. */
        public bool $hasServer,
        /** The team's servers for "A Docker host" (D143). */
        public array $dockerHosts = [],
    ) {}
}
