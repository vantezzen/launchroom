<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * What an import item's steps recorded besides the typed id columns
 * (`import_run_items.state`, docs/25 §6.2), so a retry or a restart
 * continues instead of creating twice. Ids, counts and times only.
 */
final class ImportItemState extends Data
{
    /**
     * @param  array<string, int>  $services  project items: blueprint key => created service id
     * @param  list<int>  $deployments  project items: the deployments of the deploy step
     * @param  list<int>  $prepared  project items: service instances started alone for the copy (prepare_import)
     */
    public function __construct(
        public array $services = [],
        public ?int $environmentId = null,
        public array $deployments = [],
        /** The attempt the deployments belong to: a retry deploys again. */
        public ?int $deployAttempt = null,
        public array $prepared = [],
        /** Database items: the server the copy runs on (its slot) and what the daemon task is for. */
        public ?int $serverId = null,
        /** inspect | import | verify */
        public ?string $task = null,
        public ?int $sourceBytes = null,
        public ?int $importedTables = null,
        public ?int $targetTables = null,
        /** Redis and Valkey copies: the keys the copy reported and the keys the target holds at verify. */
        public ?int $importedKeys = null,
        public ?int $targetKeys = null,
        /**
         * Database items: the first copy as launchroomd measured it (D145):
         * its duration, the database's size after it, its rows (Postgres,
         * MySQL: from statistics) or keys, and the jobs it ran with. The
         * cutover page estimates the final copy from them.
         */
        public ?int $firstCopyMs = null,
        public ?int $firstCopyBytes = null,
        public ?int $firstCopyRows = null,
        public ?int $firstCopyKeys = null,
        public ?int $firstCopyJobs = null,
        /** ISO 8601: the last copy that finished (Copy latest data). */
        public ?string $copiedAt = null,
        /** A copy again with replace was asked for (Copy latest data): its apps are held until it ended. */
        public bool $copyAgain = false,
        /** Copy latest data: the database it replaces (its dependents are held) and since when (ISO 8601). */
        public ?int $databaseInstanceId = null,
        public ?string $holdingSince = null,
        /** The Needs-you question it waits for (a database waiting to be reached, a domain in use). */
        public ?string $question = null,
        /** Upload paths: uploads finished after this time count (ISO 8601). */
        public ?string $waitingSince = null,
        /** Database upload paths: the uploaded file (data_transfers.id) the copy reads. */
        public ?int $transferId = null,
        /** Supabase copies: the step and attempt a fresh database login was opened at the source for (`copy:1`). */
        public ?string $login = null,
        /** Bucket items (D144): the source's objects, what the target held already, what was copied and what couldn't be fetched. */
        public ?int $objects = null,
        public ?int $presentObjects = null,
        public ?int $copiedObjects = null,
        public ?int $failedObjects = null,
        /**
         * Bucket items: the imported database's columns holding old URLs
         * (the read-only scan), most rows first. Schema names and counts only.
         *
         * @var list<array{table: string, column: string, rows: int, capped: bool}>|null
         */
        public ?array $urlColumns = null,
    ) {}

    /**
     * A copy with some fields changed (the cast saves what is assigned).
     *
     * @param  array<string, mixed>  $changes
     */
    public function changed(array $changes): self
    {
        return self::from([...$this->toArray(), ...$changes]);
    }
}
