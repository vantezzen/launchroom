<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Railway;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\MissingScope;
use App\Data\Imports\SourceAccount;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\SourceReader;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;

/**
 * Reads Railway (docs/25 §2.3, research 02 §4) through its GraphQL API with
 * an account token (every workspace it reaches) or a workspace token (one
 * workspace). `SourceConnection::$scope` limits an account token to one
 * workspace id. Discovery is a few large documents behind a per-token
 * request budget; a rate limit pauses it with the steps read so far as the
 * checkpoint (RailwayDiscovery).
 *
 * Variables are read rendered and unrendered, so `${{Postgres.DATABASE_URL}}`
 * and `${{shared.KEY}}` stay references; sealed variables have no value and
 * are marked unreadable.
 */
final readonly class RailwayReader implements SourceReader
{
    public function __construct(
        private RailwayApi $api,
    ) {}

    public function kind(): ImportSourceKind
    {
        return ImportSourceKind::Railway;
    }

    public function verify(SourceConnection $connection): SourceAccount
    {
        $quiet = new class implements DiscoveryProgress
        {
            public function report(DiscoveryPhase $phase, int $done, ?int $total = null): void {}
        };
        $account = new RailwayDiscovery($this->api, $connection, new SealedValues, $quiet)->account();
        $workspaces = array_values(array_filter(is_array($account['workspaces'] ?? null) ? $account['workspaces'] : [], is_array(...)));
        $names = array_map(static fn (array $workspace): string => 'Workspace '.(is_string($workspace['name'] ?? null) ? $workspace['name'] : ''), $workspaces);
        $kind = ($account['kind'] ?? null) === 'workspace' ? 'workspace' : 'account';

        if ($connection->scope !== null && ! in_array($connection->scope, array_column($workspaces, 'id'), true)) {
            throw SourceReaderFailed::missingScopes('This token doesn’t reach the chosen Railway workspace.', [new MissingScope('workspace', 'Create the token with your account, or for that workspace.')]);
        }

        return new SourceAccount(
            name: is_string($account['name'] ?? null) ? $account['name'] : 'Railway',
            scope: $kind === 'workspace' && count($workspaces) === 1 && is_string($workspaces[0]['id'] ?? null) ? $workspaces[0]['id'] : $connection->scope,
            scopes: [$kind === 'workspace' ? 'Workspace token' : 'Account token', ...$names],
        );
    }

    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult
    {
        $discovery = new RailwayDiscovery($this->api, $connection, $values, $progress, $checkpoint instanceof DiscoveryCheckpoint ? $checkpoint->state : []);

        try {
            $discovery->run();
        } catch (SourceReaderFailed $e) {
            if ($e->reason === SourceFailureReason::RateLimited && $e->retryAt instanceof CarbonImmutable) {
                return DiscoveryResult::paused(new DiscoveryCheckpoint($discovery->state, $discovery->done(), $discovery->total()), $e->retryAt);
            }

            throw $e;
        }

        return DiscoveryResult::complete(new RailwayInventory($values)->build($discovery->state, $discovery->warnings));
    }
}
