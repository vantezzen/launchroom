<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Vercel;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\MissingScope;
use App\Data\Imports\SourceAccount;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\ReadsRepositoryFiles;
use App\Services\Imports\Readers\SourceReader;
use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\VercelJson;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;

/**
 * Reads Vercel (docs/25 §2.3, research 02 §1) through its REST API with an
 * access token whose scope is the account or a team.
 * `SourceConnection::$scope` limits it to one team id. Discovery reads
 * project by project (VercelDiscovery); Vercel's per-endpoint rate limits
 * pause it with the projects read so far as the checkpoint. A project
 * without a linked repository gets its vercel.json read once the user
 * picks one (ReadsRepositoryFiles).
 */
final readonly class VercelReader implements ReadsRepositoryFiles, SourceReader
{
    /** Hosts in a value that mean "still at Vercel". */
    public const array SOURCE_HOSTS = [VercelProject::GENERATED_SUFFIX];

    public function __construct(
        private VercelApi $api,
    ) {}

    public function kind(): ImportSourceKind
    {
        return ImportSourceKind::Vercel;
    }

    public function verify(SourceConnection $connection): SourceAccount
    {
        $discovery = $this->discovery($connection, new SealedValues);
        $teams = $discovery->teams();

        try {
            $user = $this->api->get($connection, '/v2/user', null) ?? [];
        } catch (SourceReaderFailed) {
            // A team token may not read its user; the team's name serves.
            $user = [];
        }

        $user = is_array($user['user'] ?? null) ? $user['user'] : [];

        if ($teams === []) {
            throw SourceReaderFailed::missingScopes(
                $connection->scope === null ? 'This Vercel token reaches no team.' : 'This Vercel token doesn’t reach the chosen team.',
                [new MissingScope('team', 'Create the token with your account or that team as its scope.')],
            );
        }

        $name = count($teams) === 1 ? $teams[0]['name'] : (is_string($user['name'] ?? null) && $user['name'] !== '' ? $user['name'] : (is_string($user['username'] ?? null) ? $user['username'] : 'Vercel'));

        return new SourceAccount(
            name: $name,
            scope: count($teams) === 1 ? $teams[0]['id'] : $connection->scope,
            scopes: array_map(static fn (array $team): string => 'Team '.$team['name'], $teams),
        );
    }

    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult
    {
        $discovery = $this->discovery($connection, $values, $progress, $checkpoint instanceof DiscoveryCheckpoint ? $checkpoint->state : []);

        try {
            $discovery->run();
        } catch (SourceReaderFailed $e) {
            if ($e->reason === SourceFailureReason::RateLimited && $e->retryAt instanceof CarbonImmutable) {
                return DiscoveryResult::paused(new DiscoveryCheckpoint($discovery->state, $discovery->done(), $discovery->total()), $e->retryAt);
            }

            throw $e;
        }

        $teams = $discovery->teams();

        return DiscoveryResult::complete(new SourceInventory(
            source: ImportSourceKind::Vercel,
            account: count($teams) === 1 ? $teams[0]['name'] : 'Vercel',
            readAt: CarbonImmutable::now()->toIso8601String(),
            projects: $discovery->projects(),
            sourceHosts: self::SOURCE_HOSTS,
            warnings: $discovery->warnings(),
        ));
    }

    public function repositoryFiles(SourceService $service): array
    {
        return [trim(($service->git->rootDirectory ?? '').'/'.VercelJson::FILE, '/')];
    }

    /**
     * vercel.json of a picked repository: what discovery would have read
     * with it, for the project's service in every environment.
     */
    public function applyRepositoryFiles(SourceInventory $inventory, SealedValues $values, string $serviceRef, array $files): void
    {
        $content = $files[trim(($this->service($inventory, $serviceRef)?->git->rootDirectory ?? '').'/'.VercelJson::FILE, '/')] ?? $files[VercelJson::FILE] ?? null;

        if ($content === null) {
            return;
        }

        try {
            $config = VercelJson::parse($content);
        } catch (ConfigFileInvalid $e) {
            $inventory->warnings[] = $e->getMessage();

            return;
        }

        $project = new VercelProject($values);

        foreach ($inventory->projects as $sourceProject) {
            foreach ($sourceProject->environments as $environment) {
                foreach ($environment->services as $service) {
                    if ($service->ref === $serviceRef) {
                        $project->applyConfig($service, $config);
                    }
                }
            }
        }
    }

    private function service(SourceInventory $inventory, string $ref): ?SourceService
    {
        foreach ($inventory->projects as $project) {
            foreach ($project->environments as $environment) {
                foreach ($environment->services as $service) {
                    if ($service->ref === $ref) {
                        return $service;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function discovery(SourceConnection $connection, SealedValues $values, ?DiscoveryProgress $progress = null, array $state = []): VercelDiscovery
    {
        return new VercelDiscovery($this->api, $connection, $values, $progress ?? new class implements DiscoveryProgress
        {
            public function report(DiscoveryPhase $phase, int $done, ?int $total = null): void {}
        }, $state);
    }
}
