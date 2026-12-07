<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Supabase;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\MissingScope;
use App\Data\Imports\SourceAccount;
use App\Data\Imports\SourceInventory;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\OpensDatabaseLogins;
use App\Services\Imports\Readers\SourceReader;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;

/**
 * Supabase Cloud (docs/25 §2.4): every project the token reaches becomes
 * launchroom's Supabase template with the project's keys and settings, and
 * its database is restored into the template's (roles, schemas, data, sign-in
 * users) after the first deploy. Read with a personal access token; the
 * database through a temporary read-only login on the session pooler.
 */
final readonly class SupabaseReader implements OpensDatabaseLogins, SourceReader
{
    /** Hosts in a value that mean "still at Supabase". */
    public const array SOURCE_HOSTS = ['.supabase.co', '.supabase.com', '.supabase.in'];

    public function __construct(
        private SupabaseApi $api,
    ) {}

    public function kind(): ImportSourceKind
    {
        return ImportSourceKind::Supabase;
    }

    public function verify(SourceConnection $connection): SourceAccount
    {
        $organizations = $this->list($connection, '/v1/organizations');
        $projects = $this->projects($connection);

        if ($connection->scope !== null && ! $this->inScope($connection->scope, $organizations, $projects)) {
            throw SourceReaderFailed::missingScopes('This token doesn’t reach the chosen Supabase organization or project.', [new MissingScope('organization', 'Create the token with access to that organization or project.')]);
        }

        if ($projects === []) {
            throw SourceReaderFailed::missingScopes('This token reaches no Supabase project.', [new MissingScope('projects', 'Give the token Read access to Projects.')]);
        }

        $names = array_values(array_filter(array_map(static fn (array $organization): ?string => V::string($organization, 'name'), $organizations), is_string(...)));

        return new SourceAccount(
            name: count($names) === 1 ? $names[0] : 'Supabase',
            scope: $connection->scope,
            scopes: array_map(static fn (string $name): string => 'Organization '.$name, $names),
        );
    }

    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult
    {
        $organizations = $this->list($connection, '/v1/organizations');
        $projects = $this->projects($connection);

        if ($connection->scope !== null) {
            $projects = array_values(array_filter($projects, static fn (array $project): bool => in_array($connection->scope, [V::string($project, 'ref'), V::string($project, 'organization_slug')], true)));
        }

        $names = array_values(array_filter(array_map(static fn (array $organization): ?string => V::string($organization, 'name'), $organizations), is_string(...)));
        $inventory = new SourceInventory(
            source: ImportSourceKind::Supabase,
            account: count($names) === 1 ? $names[0] : 'Supabase',
            readAt: CarbonImmutable::now()->toIso8601ZuluString(),
            sourceHosts: self::SOURCE_HOSTS,
        );
        $total = count($projects);
        $progress->report(DiscoveryPhase::Projects, 0, $total);

        foreach ($projects as $index => $project) {
            $read = new SupabaseProject($this->api, $connection, $values)->read($project);
            array_push($inventory->warnings, ...$read['warnings']);

            if ($read['project'] !== null) {
                $inventory->projects[] = $read['project'];
            }

            $progress->report(DiscoveryPhase::Projects, $index + 1, $total);
        }

        return DiscoveryResult::complete($inventory);
    }

    public function openDatabaseLogin(SourceConnection $connection, string $databaseRef): string
    {
        $project = $this->api->get($connection, '/v1/projects/'.rawurlencode($databaseRef));

        if ($project === null) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'The Supabase project is gone, or this token no longer reaches it.');
        }

        return new SupabaseProject($this->api, $connection, new SealedValues)->login($databaseRef)
            ?? throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Supabase didn’t name the session pooler of this project.');
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @throws SourceReaderFailed
     */
    private function projects(SourceConnection $connection): array
    {
        return array_values(array_filter($this->list($connection, '/v1/projects'), static fn (array $project): bool => V::string($project, 'ref') !== null && preg_match(SupabaseProject::REF, V::string($project, 'ref')) === 1));
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @throws SourceReaderFailed
     */
    private function list(SourceConnection $connection, string $path): array
    {
        $answer = $this->api->get($connection, $path) ?? [];

        return array_is_list($answer) ? array_values(array_filter($answer, is_array(...))) : throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Supabase’s API answered in a shape launchroom doesn’t know.');
    }

    /**
     * @param  list<array<array-key, mixed>>  $organizations
     * @param  list<array<array-key, mixed>>  $projects
     */
    private function inScope(string $scope, array $organizations, array $projects): bool
    {
        return array_any($organizations, static fn (array $organization): bool => V::string($organization, 'slug') === $scope)
            || array_any($projects, static fn (array $project): bool => V::string($project, 'ref') === $scope);
    }
}
