<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Fly;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\SourceAccount;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\ReadsRepositoryFiles;
use App\Services\Imports\Readers\SourceReader;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\ConfigFiles\FlyToml;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;

/**
 * Reads one Fly.io organization (docs/25 §2.4) through the Machines API:
 * apps, their Machines by process group, volumes, secret names,
 * certificates and Managed Postgres clusters. Fly names no repository
 * (apps deploy from flyctl), so the plan asks for it and fly.toml is read
 * from the picked one. Secrets are never readable outside the app's own
 * Machines: they arrive as values the user fills in.
 */
final readonly class FlyReader implements ReadsRepositoryFiles, SourceReader
{
    /**
     * `SourceGit::$provider` of an app Fly built (`registry.fly.io/<app>`):
     * the source kind's value, so the planner asks to pick the repository
     * and says Fly doesn't name it.
     */
    public const string PROVIDER = ImportSourceKind::Fly->value;

    /** The organization a token without a chosen one reads: the caller's personal one. */
    public const string PERSONAL = 'personal';

    public function __construct(
        private FlyApi $api,
    ) {}

    public function kind(): ImportSourceKind
    {
        return ImportSourceKind::Fly;
    }

    public function verify(SourceConnection $connection): SourceAccount
    {
        $organization = $this->organization($connection);
        $answer = $this->api->get($connection, '/v1/apps', ['org_slug' => $organization]);

        if ($answer === null) {
            throw SourceReaderFailed::missingScopes("This Fly.io token doesn’t reach the organization {$organization}.", [FlyApi::organization()]);
        }

        $apps = V::rows($answer, 'apps');
        $name = V::string(V::object($apps[0] ?? [], 'organization'), 'name') ?? $organization;

        return new SourceAccount(name: $name, scope: $organization, scopes: ["Organization {$name}"]);
    }

    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult
    {
        $discovery = new FlyDiscovery($this->api, $connection, $values, $progress, $this->organization($connection), $checkpoint instanceof DiscoveryCheckpoint ? $checkpoint->state : []);

        try {
            $discovery->run();
        } catch (SourceReaderFailed $e) {
            if ($e->reason === SourceFailureReason::RateLimited && $e->retryAt instanceof CarbonImmutable) {
                return DiscoveryResult::paused(new DiscoveryCheckpoint($discovery->state, $discovery->done(), $discovery->total()), $e->retryAt);
            }

            throw $e;
        }

        return DiscoveryResult::complete($discovery->inventory());
    }

    public function repositoryFiles(SourceService $service): array
    {
        return $service->git instanceof SourceGit ? [FlyToml::FILE] : [];
    }

    public function applyRepositoryFiles(SourceInventory $inventory, SealedValues $values, string $serviceRef, array $files): void
    {
        new FlyRepositoryConfig($values)->apply($inventory, $serviceRef, $files);
    }

    private function organization(SourceConnection $connection): string
    {
        $scope = trim((string) $connection->scope);

        return $scope === '' ? self::PERSONAL : $scope;
    }
}
