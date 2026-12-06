<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Git\SourceRepository;
use App\Contracts\Imports\RepositoryFiles;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Models\Imports\ImportRun;
use App\Models\Team;
use App\Services\Git\GitProviders;
use App\Services\Imports\Readers\ReadsRepositoryFiles;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Throwable;

/**
 * When the user picks the repository of a service the source doesn't name
 * or the team didn't reach during discovery, reads the config files the
 * platform keeps there (Procfile, app.json, heroku.yml, render.yaml,
 * vercel.json, netlify.toml, `_redirects`, `_headers`) through the team's
 * git connection, read-only
 * (docs/25 §2.2), and lets the source's reader add what they say to the
 * run's inventory. Repositories the source names are read during
 * discovery (SourceConnection::$files). A file that can't be read is left
 * out; nothing here stops an import.
 */
final readonly class ImportRepositoryFiles
{
    /** Bytes of one file at most (render.yaml's limit; the parsers enforce their own). */
    public const int MAX_BYTES = 262144;

    public function __construct(
        private SourceReaderRegistry $readers,
        private GitProviders $providers,
        private ImportVault $vault,
    ) {}

    /**
     * During discovery: the files of every production service's
     * repository the team's connections reach (SourceConnection::$files),
     * once per $group (a repository and branch, or an app).
     *
     * @param  callable(SourceService): string  $group
     */
    public static function duringDiscovery(ReadsRepositoryFiles $reader, SourceConnection $connection, SourceInventory $inventory, SealedValues $values, callable $group): void
    {
        $files = $connection->files;

        if (! $files instanceof RepositoryFiles) {
            return;
        }

        $seen = [];

        foreach (self::services($inventory) as $service) {
            $git = $service->git;
            $key = $group($service);

            if ($git === null || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $found = [];

            foreach ($reader->repositoryFiles($service) as $path) {
                $content = $files->read($git, $path);

                if ($content !== null && strlen($content) <= self::MAX_BYTES) {
                    $found[$path] = $content;
                }
            }

            if ($found !== []) {
                $reader->applyRepositoryFiles($inventory, $values, $service->ref, $found);
            }
        }
    }

    /**
     * The user picked the repository of $serviceRef (a pick_repository
     * answer while planning): its files go into the run's inventory.
     * Call it outside the run's lock: it reads the repository.
     */
    public function afterPick(ImportRun $run, string $serviceRef, string $repositoryId): void
    {
        $reader = $this->reader(ImportSourceKind::from($run->source_kind));

        if (! $reader instanceof ReadsRepositoryFiles || $run->status !== ImportRunStatus::Planning) {
            return;
        }

        $inventory = $this->vault->inventory($run);

        if (! $inventory instanceof SourceInventory) {
            return;
        }

        $service = array_find(self::services($inventory), static fn (SourceService $service): bool => $service->ref === $serviceRef);
        $team = Team::query()->find($run->team_id);
        $repository = $team instanceof Team ? $this->providers->repository($team, $repositoryId) : null;

        if (! $service instanceof SourceService || ! $repository instanceof SourceRepository) {
            return;
        }

        $paths = $reader->repositoryFiles($service);
        $files = $paths === [] ? [] : $this->read($repository, null, $paths);

        if ($files === []) {
            return;
        }

        $values = $this->vault->values($run);
        $reader->applyRepositoryFiles($inventory, $values, $serviceRef, $files);
        $this->vault->storeInventory($run, $inventory);
        $this->vault->storeValues($run, $values);
        $run->save();
    }

    /**
     * @param  list<string>  $paths
     * @return array<string, string> path => content, for the files that exist and could be read
     */
    private function read(SourceRepository $repository, ?string $branch, array $paths): array
    {
        $ref = $repository->repositoryRef();
        $provider = $this->providers->for($ref->provider);
        $branch ??= $repository->repositoryDefaultBranch();

        if (! $provider->canReadFiles() || $branch === null) {
            return [];
        }

        $files = [];

        foreach ($paths as $path) {
            try {
                $content = $provider->fileAtRef($ref, $path, $branch);
            } catch (Throwable) {
                // RepositoryFileUnavailable, or a connection that went away: the file is left out.
                continue;
            }

            if ($content !== null && strlen($content) <= self::MAX_BYTES) {
                $files[$path] = $content;
            }
        }

        return $files;
    }

    /**
     * The production services of every project (other environments are
     * built from the same repositories).
     *
     * @return list<SourceService>
     */
    private static function services(SourceInventory $inventory): array
    {
        $services = [];

        foreach ($inventory->projects as $project) {
            array_push($services, ...($project->production()->services ?? []));
        }

        return $services;
    }

    private function reader(ImportSourceKind $kind): ?object
    {
        return $this->readers->supports($kind) ? $this->readers->for($kind) : null;
    }
}
