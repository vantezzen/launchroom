<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Data\Protocol\V1\Resources;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;

/**
 * Inspects a database or imports into it (protocol DbImportSpec, D55).
 * `targetDatabase` names another logical database of the service to import
 * into, created when missing (D134); null is the service's own database.
 */
final class DbImportSpec extends TaskSpec
{
    /**
     * @param  'inspect'|'import'  $mode
     */
    public function __construct(
        public string $mode,
        public string $engine,
        public string $workload,
        public Resources $resources,
        public ?DbImportSource $source = null,
        public ?string $targetDatabase = null,
        public ?bool $replace = null,
    ) {}

    public function type(): DaemonTaskType
    {
        return DaemonTaskType::DbImport;
    }

    /**
     * Older servers refuse a remote file source and a target database
     * (strict decoding). Creators check the feature first, with a message.
     */
    public function requiredFeatures(): array
    {
        return $this->targetDatabase !== null || $this->source?->kind === 'remote_file' ? [DaemonFeature::ProjectImports] : [];
    }
}
