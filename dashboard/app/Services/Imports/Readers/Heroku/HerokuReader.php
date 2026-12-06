<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Heroku;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\MissingScope;
use App\Data\Imports\SourceAccount;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Enums\Imports\ImportSourceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\ImportRepositoryFiles;
use App\Services\Imports\Readers\ReadsRepositoryFiles;
use App\Services\Imports\Readers\SourceReader;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;

/**
 * Reads Heroku (docs/25 §2.2, research 02 §3) through the Platform API
 * with a direct authorization that has the `read-protected` scope (config
 * vars are runtime secrets; `read` alone can't see them). A team name or
 * id in `SourceConnection::$scope` limits the reading to that team's apps.
 *
 * The Platform API doesn't say which repository an app deploys from
 * (GitHub's link lives in an undocumented service): the newest build's
 * source archive names it when it came from GitHub, else the plan asks
 * (`pick_repository`). The Procfile, app.json and heroku.yml are read
 * from the repository once it is known (ReadsRepositoryFiles).
 */
final readonly class HerokuReader implements ReadsRepositoryFiles, SourceReader
{
    /**
     * `SourceGit::$provider` of an app whose repository Heroku doesn't name
     * (the repository is the app's name). The source kind's value: the
     * planner asks to pick the repository and says Heroku doesn't name it.
     */
    public const string PROVIDER = ImportSourceKind::Heroku->value;

    public function __construct(
        private HerokuApi $api,
    ) {}

    public function kind(): ImportSourceKind
    {
        return ImportSourceKind::Heroku;
    }

    public function verify(SourceConnection $connection): SourceAccount
    {
        // `/account` needs the identity (or global) scope; read-protected may not read it.
        $account = $this->api->object($connection, '/account', optional: true);
        $teams = $this->api->list($connection, '/teams', optional: true);
        $names = array_values(array_filter(array_map(static fn (array $team): ?string => V::string($team, 'name'), $teams), is_string(...)));

        if ($connection->scope !== null && ! in_array($connection->scope, [...$names, ...array_filter(array_map(static fn (array $team): ?string => V::string($team, 'id'), $teams))], true)) {
            throw SourceReaderFailed::missingScopes('This token doesn’t reach the chosen Heroku team.', [new MissingScope('team', 'Create the authorization with an account in that team.')]);
        }

        $apps = $this->api->list($connection, $connection->scope === null ? '/apps' : '/teams/'.rawurlencode($connection->scope).'/apps', range: 'id ..; max=1', pages: 1);
        $first = $apps === [] ? null : V::string($apps[0], 'id');
        $protected = $first === null || $this->api->allowed($connection, "/apps/{$first}/config-vars");

        return new SourceAccount(
            name: $account === null ? ($connection->scope ?? 'Heroku') : (V::string($account, 'name') ?? V::string($account, 'email') ?? 'Heroku'),
            scope: $connection->scope,
            scopes: [...($protected && $first !== null ? ['read-protected'] : []), ...array_map(static fn (string $team): string => "Team {$team}", $names)],
            missing: $protected ? [] : [HerokuApi::readProtected()],
        );
    }

    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult
    {
        $account = $this->api->object($connection, '/account', optional: true);
        $name = $account === null ? ($connection->scope ?? 'Heroku') : (V::string($account, 'name') ?? V::string($account, 'email') ?? 'Heroku');

        $inventory = new HerokuDiscovery($this->api, $connection, $values, $progress, $name)->run();
        // Apps whose newest build names its GitHub repository: their Procfile, app.json and heroku.yml now; the others once the user picks it.
        ImportRepositoryFiles::duringDiscovery($this, $connection, $inventory, $values, static fn (SourceService $service): string => explode('/', $service->ref, 2)[0]);

        return DiscoveryResult::complete($inventory);
    }

    public function repositoryFiles(SourceService $service): array
    {
        return HerokuRepositoryConfig::FILES;
    }

    public function applyRepositoryFiles(SourceInventory $inventory, SealedValues $values, string $serviceRef, array $files): void
    {
        new HerokuRepositoryConfig($values)->apply($inventory, $serviceRef, $files);
    }
}
