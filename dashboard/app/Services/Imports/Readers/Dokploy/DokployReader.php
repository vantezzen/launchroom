<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Dokploy;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\MissingScope;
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
 * Reads a Dokploy instance (docs/25 §2.3, research 03 §1): `project.all`,
 * then `project.one` per project (environments with their variables) and
 * one `.one` read per service, which already carries domains, redirects,
 * mounts and backups. Schedules come from `schedule.list`, backup files
 * from `backup.listBackupFiles` with the destination's S3 keys.
 *
 * The key must belong to the organization's owner or an admin: a member's
 * key only sees what is shared with it, and the import would silently miss
 * the rest.
 */
final readonly class DokployReader implements SourceReader
{
    public function __construct(
        private DokployApi $api,
    ) {}

    public function kind(): ImportSourceKind
    {
        return ImportSourceKind::Dokploy;
    }

    public static function ownerScope(): MissingScope
    {
        return new MissingScope('owner or admin', 'A member’s key only sees the projects shared with that member, so the import would miss the rest. Create the key with the owner’s or an admin’s account.');
    }

    public function verify(SourceConnection $connection): SourceAccount
    {
        $version = $this->api->query($connection, 'settings.getDokployVersion', verified: false);

        if (! is_string($version) || preg_match('/^v?\d+\.\d+/', $version) !== 1) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'The address answered, but not like Dokploy’s API. Enter the address you open Dokploy at.');
        }

        $organizations = $this->list($this->api->query($connection, 'organization.all', verified: false));
        $projects = count($organizations) > 1 ? $this->list($this->api->query($connection, 'project.all', verified: false)) : [];
        [$organization, $role] = $this->organization($organizations, $projects);

        return new SourceAccount(
            name: V::string($organization, 'name') ?? 'Dokploy',
            scope: V::string($organization, 'id'),
            scopes: [$role],
            missing: in_array($role, ['owner', 'admin'], true) ? [] : [self::ownerScope()],
        );
    }

    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult
    {
        $progress->report(DiscoveryPhase::Projects, 0);
        $organizations = $this->list($this->api->query($connection, 'organization.all'));
        $projects = $this->list($this->api->query($connection, 'project.all'));
        [$organization, $role] = $this->organization($organizations, $projects);

        if (! in_array($role, ['owner', 'admin'], true)) {
            throw SourceReaderFailed::missingScopes('This Dokploy key belongs to a member, who only sees part of the organization.', [self::ownerScope()]);
        }

        $panelHost = V::host($connection->baseUrl) ?? '';
        $servers = [];

        foreach ($this->list($this->api->optional($connection, 'server.all')) as $server) {
            if (($id = V::string($server, 'serverId')) !== null && ($ip = V::string($server, 'ipAddress')) !== null) {
                $servers[$id] = $ip;
            }
        }

        $destinations = [];

        foreach ($this->list($this->api->optional($connection, 'destination.all')) as $destination) {
            if (($id = V::string($destination, 'destinationId')) !== null) {
                $destinations[$id] = $destination;
            }
        }

        $reader = new DokployDiscovery($this->api, $connection, $values, $progress, $panelHost, $servers, $destinations, $this->count($projects));
        $sourceProjects = [];

        foreach ($projects as $project) {
            if (($id = V::string($project, 'projectId')) !== null) {
                $sourceProjects[] = $reader->project($id);
            }
        }

        return DiscoveryResult::complete(new SourceInventory(
            source: ImportSourceKind::Dokploy,
            account: V::string($organization, 'name') ?? 'Dokploy',
            readAt: CarbonImmutable::now()->toIso8601String(),
            projects: $sourceProjects,
            sourceHosts: array_values(array_unique(array_filter([$panelHost, ...array_values($servers), '.traefik.me', '.sslip.io'], static fn (string $host): bool => $host !== ''))),
            warnings: array_values(array_unique($reader->warnings)),
        ));
    }

    /**
     * The organization the key works in (the one its projects belong to)
     * and the key owner's role there.
     *
     * @param  list<array<array-key, mixed>>  $organizations
     * @param  list<array<array-key, mixed>>  $projects
     * @return array{array<array-key, mixed>, string}
     *
     * @throws SourceReaderFailed
     */
    private function organization(array $organizations, array $projects): array
    {
        $id = $projects === [] ? null : V::string($projects[0], 'organizationId');
        $organization = array_find($organizations, static fn (array $row): bool => $id === null || V::string($row, 'id') === $id) ?? $organizations[0] ?? null;

        if ($organization === null) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Dokploy didn’t say which organization this key belongs to. Create the key again in Settings → Profile → API/CLI.');
        }

        return [$organization, V::string(V::rows($organization, 'members')[0] ?? [], 'role') ?? 'member'];
    }

    /**
     * Services the progress line counts.
     *
     * @param  list<array<array-key, mixed>>  $projects
     */
    private function count(array $projects): int
    {
        $total = 0;

        foreach ($projects as $project) {
            foreach (V::rows($project, 'environments') as $environment) {
                foreach (['applications', 'compose', ...array_keys(DokployDiscovery::DATABASES), 'libsql'] as $type) {
                    $total += count(V::rows($environment, $type));
                }
            }
        }

        return $total;
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @throws SourceReaderFailed
     */
    private function list(mixed $answer): array
    {
        if ($answer === null) {
            return [];
        }

        if (! is_array($answer) || ! array_is_list($answer)) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Dokploy answered in a shape launchroom doesn’t know. Check that it runs a current version.');
        }

        return array_values(array_filter($answer, is_array(...)));
    }
}
