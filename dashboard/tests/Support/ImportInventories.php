<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Data\Imports\DataAccess;
use App\Data\Imports\ImportServerData;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDatabaseUser;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVariableReference;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\Git\GitProviderKind;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceServiceKind;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\Team;
use App\Services\Imports\ImportVault;
use App\Support\Imports\PlannerContext;
use App\Support\Imports\SealedValues;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Builds source inventories for planner tests the way a reader would: every
 * value goes into the vault, the inventory holds refs (docs/25 §7).
 * IM3 adds fixture-based inventories from recorded API responses.
 */
final class ImportInventories
{
    public SealedValues $values;

    public function __construct()
    {
        $this->values = new SealedValues;
    }

    public function seal(?string $value): ?string
    {
        return $value === null ? null : $this->values->seal($value);
    }

    /**
     * @param  array<string, string|null>  $variables  key => value; null: the source doesn't hand it out
     * @return list<SourceVariable>
     */
    public function variables(array $variables, bool $secret = false): array
    {
        $list = [];

        foreach ($variables as $key => $value) {
            $list[] = new SourceVariable(key: (string) $key, value: $this->seal($value), readable: $value !== null, secret: $secret);
        }

        return $list;
    }

    /**
     * A variable kept unrendered at the source (`${{Postgres.DATABASE_URL}}`).
     *
     * @param  list<SourceVariableReference>  $references
     */
    public function reference(string $key, string $template, string $rendered, array $references): SourceVariable
    {
        return new SourceVariable(key: $key, value: $this->seal($rendered), template: $this->seal($template), references: $references);
    }

    /**
     * @param  list<string>  $hostnames
     * @param  list<string>  $databases
     */
    public function postgres(string $ref, string $name, array $hostnames, array $databases = ['app'], string $user = 'postgres', string $password = 'source-db-password', ?string $url = null, bool $public = true, ?int $sizeBytes = null, ?DataUnlock $unlock = null, ?string $image = null, SourceDatabaseEngine $engine = SourceDatabaseEngine::Postgres, ?string $version = '17', array $extraUsers = []): SourceDatabase
    {
        return new SourceDatabase(
            ref: $ref,
            name: $name,
            engine: $engine,
            version: $version,
            image: $image,
            hostnames: $hostnames,
            databases: $databases,
            users: [new SourceDatabaseUser($user, $this->seal($password)), ...array_map(fn (string $extra): SourceDatabaseUser => new SourceDatabaseUser($extra, $this->seal('other')), $extraUsers)],
            access: new DataAccess(url: $this->seal($url), public: $public, unlock: $unlock),
            sizeBytes: $sizeBytes,
        );
    }

    /**
     * @param  list<SourceVariable>  $variables
     * @param  array<string, mixed>  $overrides
     */
    public function app(string $ref, string $name, array $variables = [], string $repository = 'octo/shop', array $overrides = []): SourceService
    {
        return new SourceService(...[
            'ref' => $ref,
            'name' => $name,
            'kind' => SourceServiceKind::App,
            'git' => new SourceGit('github', $repository, 'main'),
            'port' => 3000,
            'variables' => $variables,
            'hostnames' => [$ref],
            ...$overrides,
        ]);
    }

    /**
     * @param  list<SourceService>  $services
     * @param  list<SourceDatabase>  $databases
     * @param  list<SourceVariable>  $shared
     * @param  list<string>  $otherEnvironments  names of non-production environments
     */
    public static function project(string $ref, string $name, array $services = [], array $databases = [], array $shared = [], array $otherEnvironments = []): SourceProject
    {
        return new SourceProject($ref, $name, [
            new SourceEnvironment($ref.'-production', 'production', true, $services, $databases, $shared),
            ...array_map(static fn (string $environment): SourceEnvironment => new SourceEnvironment($ref.'-'.$environment, $environment), $otherEnvironments),
        ]);
    }

    /**
     * @param  list<SourceProject>  $projects
     * @param  list<string>  $sourceHosts
     */
    public static function inventory(ImportSourceKind $source, array $projects, array $sourceHosts = []): SourceInventory
    {
        return new SourceInventory($source, 'acme', '2026-12-05T10:00:00+00:00', $projects, $sourceHosts);
    }

    /**
     * A team with one roomy server that reaches every repository named in $repositories.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function context(array $repositories = ['octo/shop', 'octo/blog', 'octo/admin'], array $overrides = []): PlannerContext
    {
        $picker = [];

        foreach ($repositories as $index => $repository) {
            $picker['github:'.$repository] = 'ghr_01JB7Z6X9Q3T8M5N2P4R6S8V'.str_pad((string) $index, 2, '0', STR_PAD_LEFT);
        }

        return new PlannerContext(...[
            'engines' => DatabaseEngines::fromConfig(),
            'servers' => [new ImportServerData('srv_01JB7Z6X9Q3T8M5N2P4R6S8V0W', 'fra-1', 6000, 80_000, 'linux/amd64')],
            'repositories' => $picker,
            ...$overrides,
        ]);
    }

    /**
     * A GitLab repository of $team the user picks, serving $files (path => content).
     *
     * @param  array<string, string>  $files
     */
    public static function pickedRepository(Team $team, array $files): string
    {
        GitProviderFake::setUp();
        $repository = GitProviderFake::repository(GitProviderFake::connection($team, GitProviderKind::GitLab), 42, 'acme/picked');
        Http::fake([GitProviderFake::GITLAB.'/api/v4/projects/42/repository/files/*' => function (Request $request) use ($files) {
            $path = rawurldecode((string) preg_replace('#^.*/repository/files/(.+)/raw.*$#', '$1', $request->url()));

            return isset($files[$path]) ? Http::response($files[$path]) : Http::response(['message' => '404 File Not Found'], 404);
        }]);

        return $repository->public_id;
    }

    /** A planning run of $team with $inventory in its vault. */
    public static function planningRun(Team $team, ImportSourceKind $kind, SourceInventory $inventory, SealedValues $values): ImportRun
    {
        $source = ImportSource::factory()->kind($kind)->create(['team_id' => $team->id]);
        $run = ImportRun::factory()->forSource($source)->status(ImportRunStatus::Planning)->create();
        $vault = resolve(ImportVault::class);
        $vault->storeInventory($run, $inventory);
        $vault->storeValues($run, $values);
        $run->save();

        return $run;
    }
}
