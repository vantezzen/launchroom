<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Render;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\MissingScope;
use App\Data\Imports\SourceAccount;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\ImportRepositoryFiles;
use App\Services\Imports\Readers\ReadsRepositoryFiles;
use App\Services\Imports\Readers\SourceReader;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\ConfigFiles\RenderYaml;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;

/**
 * Reads Render (docs/25 §2.2, research 02 §6) through its REST API with
 * an API key (Read only is enough). The key reaches one or more
 * workspaces; `SourceConnection::$scope` (a workspace id) limits the
 * reading to one. Postgres is copied from its external connection URL,
 * which Render's IP allow list may close (the plan says to add the
 * launchroom server's address). `render.yaml` in a service's repository
 * adds which variable reads which database (ReadsRepositoryFiles).
 */
final readonly class RenderReader implements ReadsRepositoryFiles, SourceReader
{
    public function __construct(
        private RenderApi $api,
    ) {}

    public function kind(): ImportSourceKind
    {
        return ImportSourceKind::Render;
    }

    public function verify(SourceConnection $connection): SourceAccount
    {
        $owners = $this->owners($connection);
        $names = array_map(static fn (array $owner): string => 'Workspace '.(V::string($owner, 'name') ?? V::string($owner, 'id')), $owners);
        $chosen = $connection->scope === null ? ($owners[0] ?? null) : array_find($owners, static fn (array $owner): bool => V::string($owner, 'id') === $connection->scope);

        if ($connection->scope !== null && $chosen === null) {
            throw SourceReaderFailed::missingScopes('This API key doesn’t reach the chosen Render workspace.', [new MissingScope('workspace', 'Create the key with an account in that workspace.')]);
        }

        return new SourceAccount(
            name: ($connection->scope === null && count($owners) > 1) || $chosen === null ? 'Render' : (V::string($chosen, 'name') ?? 'Render'),
            scope: $connection->scope ?? (count($owners) === 1 ? V::string($owners[0], 'id') : null),
            scopes: $names,
        );
    }

    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult
    {
        $owners = $this->owners($connection);

        if ($connection->scope !== null) {
            $owners = array_values(array_filter($owners, static fn (array $owner): bool => V::string($owner, 'id') === $connection->scope));
        }

        $account = count($owners) === 1 ? (V::string($owners[0], 'name') ?? 'Render') : 'Render';
        $ids = array_values(array_filter(array_map(static fn (array $owner): ?string => V::string($owner, 'id'), $owners), is_string(...)));

        $inventory = new RenderDiscovery($this->api, $connection, $values, $progress, $account)->run($ids);
        ImportRepositoryFiles::duringDiscovery($this, $connection, $inventory, $values, static fn (SourceService $service): string => ($service->git?->lookupKey() ?? '').'|'.$service->git?->branch);

        return DiscoveryResult::complete($inventory);
    }

    public function repositoryFiles(SourceService $service): array
    {
        return $service->git instanceof SourceGit ? [RenderYaml::FILE] : [];
    }

    public function applyRepositoryFiles(SourceInventory $inventory, SealedValues $values, string $serviceRef, array $files): void
    {
        new RenderBlueprintConfig($values)->apply($inventory, $files);
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @throws SourceReaderFailed
     */
    private function owners(SourceConnection $connection): array
    {
        $owners = $this->api->list($connection, '/owners', 'owner');

        if ($owners === []) {
            throw new SourceReaderFailed(SourceFailureReason::MissingScope, 'This API key reaches no Render workspace.');
        }

        return $owners;
    }
}
