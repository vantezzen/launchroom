<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Coolify;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\SourceAccount;
use App\Data\Imports\SourceInventory;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\SourceReader;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;

/**
 * Reads a Coolify v4 instance (docs/25 §2.3, research 03 §2): the team's
 * projects and environments with their shared variables, then every
 * application, database and service (Compose) with its variables,
 * storages, scheduled tasks and backups.
 *
 * The token needs `read` and `read:sensitive` from a team owner or admin:
 * without them Coolify leaves out every value and password. Locked
 * variables never come back, they are marked unreadable.
 */
final readonly class CoolifyReader implements SourceReader
{
    /** A field Coolify only returns with read:sensitive, per list route. */
    private const array SENSITIVE_PROBES = [
        '/databases' => 'internal_db_url',
        '/applications' => 'dockerfile',
        '/services' => 'docker_compose_raw',
    ];

    public function __construct(
        private CoolifyApi $api,
    ) {}

    public function kind(): ImportSourceKind
    {
        return ImportSourceKind::Coolify;
    }

    public function verify(SourceConnection $connection): SourceAccount
    {
        $version = $this->api->version($connection);
        $team = $this->object($this->api->get($connection, '/team'));
        $sensitive = true;

        foreach (self::SENSITIVE_PROBES as $path => $field) {
            foreach ($this->list($this->api->get($connection, $path)) as $row) {
                $sensitive = $sensitive && array_key_exists($field, $row);
            }
        }

        return new SourceAccount(
            name: V::string($team, 'name') ?? 'Coolify',
            scope: V::string($team, 'id'),
            scopes: $sensitive ? ['read', 'read:sensitive', "Coolify {$version}"] : ['read', "Coolify {$version}"],
            missing: $sensitive ? [] : [CoolifyApi::readSensitive()],
        );
    }

    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult
    {
        $progress->report(DiscoveryPhase::Projects, 0);
        $team = $this->object($this->api->get($connection, '/team'));
        $servers = $this->list($this->api->get($connection, '/servers'));
        $resources = [];

        foreach (['applications', 'databases', 'services'] as $type) {
            $resources[$type] = $this->list($this->api->get($connection, '/'.$type));

            foreach ($resources[$type] as $row) {
                if (! array_key_exists(self::SENSITIVE_PROBES['/'.$type], $row)) {
                    throw SourceReaderFailed::missingScopes('This Coolify token can’t read values and passwords.', [CoolifyApi::readSensitive()]);
                }
            }
        }

        $discovery = new CoolifyDiscovery($this->api, $connection, $values, $progress, $servers, $resources);
        $projects = [];

        foreach ($this->list($this->api->get($connection, '/projects')) as $project) {
            if (($uuid = V::string($project, 'uuid')) !== null) {
                $projects[] = $discovery->project($uuid);
            }
        }

        return DiscoveryResult::complete(new SourceInventory(
            source: ImportSourceKind::Coolify,
            account: V::string($team, 'name') ?? 'Coolify',
            readAt: CarbonImmutable::now()->toIso8601String(),
            projects: $projects,
            sourceHosts: $discovery->sourceHosts(V::host($connection->baseUrl)),
            warnings: array_values(array_unique($discovery->warnings)),
        ));
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @throws SourceReaderFailed
     */
    private function list(mixed $answer): array
    {
        if (! is_array($answer) || ! array_is_list($answer)) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Coolify answered in a shape launchroom doesn’t know. Check that it runs Coolify v4.');
        }

        return array_values(array_filter($answer, is_array(...)));
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws SourceReaderFailed
     */
    private function object(mixed $answer): array
    {
        if (! is_array($answer) || ($answer !== [] && array_is_list($answer))) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Coolify answered in a shape launchroom doesn’t know. Check that it runs Coolify v4.');
        }

        return $answer;
    }
}
