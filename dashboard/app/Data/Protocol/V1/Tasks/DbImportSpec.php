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
        /** `supabase`: a Supabase project's roles, schema and data into a Supabase template's database (D134). */
        public ?string $profile = null,
        /** Copies a large Postgres source with several jobs (pg_dump/pg_restore -j through a staging volume, D145); servers with `finalCopy`. */
        public ?bool $parallel = null,
    ) {}

    public function type(): DaemonTaskType
    {
        return DaemonTaskType::DbImport;
    }

    /**
     * Older servers refuse a remote file source and a target database
     * (strict decoding), and imports into Redis or Valkey (their engine
     * check). Creators check the features first, with a message.
     */
    public function requiredFeatures(): array
    {
        $features = $this->targetDatabase !== null || $this->source?->kind === 'remote_file' ? [DaemonFeature::ProjectImports] : [];

        if (in_array($this->engine, ['redis', 'valkey'], true)) {
            $features[] = DaemonFeature::RedisImports;
        }

        if ($this->engine === 'meilisearch') {
            $features[] = DaemonFeature::Meilisearch;
        }

        if ($this->profile !== null) {
            $features[] = DaemonFeature::SupabaseImports;
        }

        if ($this->parallel === true) {
            $features[] = DaemonFeature::FinalCopy;
        }

        if ($this->source?->kind === 'same_host') {
            $features[] = DaemonFeature::ImportRelay;
        }

        if ($this->source?->kind === 'workload') {
            $features[] = DaemonFeature::DbUpgrade;
        }

        return $features;
    }
}
