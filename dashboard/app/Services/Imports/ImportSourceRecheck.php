<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DataAccess;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceTemplate;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\ConnectionString;
use App\Support\Imports\SealedValues;

/**
 * "Check again" on a database launchroom couldn't reach (docs/25 §5): the
 * user opened it at the source after launchroom read it, so the source is
 * read once more and the database's new connection is carried into the
 * run: its inventory entry (planning recomputes the plan from it) and the
 * vault values the frozen plan's copies refer to (a running run). Nothing
 * else of the fresh reading is taken, so answers and pasted values stay.
 */
final readonly class ImportSourceRecheck
{
    public function __construct(
        private SourceReaderRegistry $readers,
        private ImportVault $vault,
    ) {}

    /**
     * Whether the database is reachable from outside now: open to the
     * internet, or behind an allow list (Render) that lets every one of
     * $serverIps in (the servers the copy may run on). Call it outside a
     * transaction: it reads the source. Returns false when it isn't, or when
     * the source can't be read (no token, rate limited, refused).
     *
     * @param  list<string>  $serverIps
     */
    public function database(ImportRun $run, string $ref, array $serverIps = []): bool
    {
        $source = $run->source;

        // A Docker host is read by a task on the server (D143), not again here: its databases come from a dump.
        if (! $source instanceof ImportSource || ! $source->hasToken() || ! $this->readers->supports($source->kind) || $source->kind === ImportSourceKind::DockerHost) {
            return false;
        }

        $fresh = new SealedValues;

        try {
            $result = $this->readers->for($source->kind)->discover($this->vault->connection($source), $fresh, new class implements DiscoveryProgress
            {
                public function report(DiscoveryPhase $phase, int $done, ?int $total = null): void {}
            });
        } catch (SourceReaderFailed) {
            return false;
        }

        $found = $result->inventory instanceof SourceInventory ? $this->find($result->inventory, $ref) : null;
        $foundAccess = $found instanceof SourceDatabase ? $found->access : $found?->template?->data;
        $url = $foundAccess?->url === null ? null : $fresh->reveal($foundAccess->url);

        $parsed = $url === null ? null : ConnectionString::parse($url);

        if (! $foundAccess instanceof DataAccess || ! $foundAccess->letsIn($serverIps) || $url === null || ! $parsed instanceof ConnectionString) {
            return false;
        }

        $inventory = $this->vault->inventory($run);
        $values = $this->vault->values($run);
        $known = $inventory instanceof SourceInventory ? $this->find($inventory, $ref) : null;
        $knownAccess = $known instanceof SourceDatabase ? $known->access : $known?->template?->data;

        if ($known === null) {
            return false;
        }

        $access = new DataAccess(url: $values->seal($url), public: $foundAccess->public, unlock: $knownAccess?->unlock, backups: $knownAccess->backups ?? [], allowList: $foundAccess->allowList);

        // A template's database (Supabase) keeps its access on the template.
        if ($known instanceof SourceDatabase) {
            $known->access = $access;
        } elseif ($known->template instanceof SourceTemplate) {
            $known->template->data = $access;
        }

        // A running run's copies read the refs its frozen plan holds.
        foreach ($run->plan->data ?? [] as $item) {
            if ($item->source === $ref && $item->urlRef !== null) {
                $values->put($item->urlRef, $item->sourceDatabase !== null && $parsed->database() !== $item->sourceDatabase ? $parsed->withDatabase($item->sourceDatabase) : $url);
            }
        }

        $this->vault->storeInventory($run, $inventory);
        $this->vault->storeValues($run, $values);
        $run->save();

        return true;
    }

    /** The database with this ref, or the template service whose database it is. */
    private function find(SourceInventory $inventory, string $ref): SourceDatabase|SourceService|null
    {
        foreach ($inventory->projects as $project) {
            foreach ($project->environments as $environment) {
                foreach ($environment->databases as $database) {
                    if ($database->ref === $ref) {
                        return $database;
                    }
                }

                foreach ($environment->services as $service) {
                    if ($service->ref === $ref && $service->template?->data instanceof DataAccess) {
                        return $service;
                    }
                }
            }
        }

        return null;
    }
}
