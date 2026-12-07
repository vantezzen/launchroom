<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Data\Imports\ImportChoices;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceImage;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVolume;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Enums\TeamRole;
use App\Models\DaemonTask;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Imports\ImportPlans;
use App\Services\Imports\ImportVault;
use App\Support\Imports\SealedValues;
use RuntimeException;

/**
 * Import runs for engine and page tests (docs/25 §6): a team with one
 * server that announced projectImports, a Dokploy source and a run in
 * planning whose inventory and values are sealed like discovery leaves
 * them. The source has an image app with a domain, a value kept by ref
 * and a link to its Postgres, which is public (copied by URL).
 */
final class ImportRuns
{
    public const string SECRET = 'sk_live_import_secret_value';

    public const string SOURCE_URL = 'postgresql://shop:source-db-password@203.0.113.50:5433/shop';

    /**
     * @return array{Team, Server, string, User}
     */
    public static function team(): array
    {
        $team = Team::factory()->create();
        [$server, $keypair] = Projects::server($team);
        $server->forceFill(['daemon_features' => [DaemonFeature::DataTransfer->value, DaemonFeature::ProjectImports->value]])->save();

        return [$team, $server->refresh(), $keypair, memberOf($team, TeamRole::Owner)];
    }

    /**
     * @param  list<SourceProject>|null  $projects
     */
    public static function planning(Team $team, User $user, ?array $projects = null, bool $keep = false, ?SealedValues $values = null, string $baseUrl = 'https://panel.example.com'): ImportRun
    {
        $values ??= new SealedValues;
        $source = ImportSource::factory()->kind(ImportSourceKind::Dokploy)->create(['team_id' => $team->id, 'keep' => $keep, 'base_url' => $baseUrl, 'created_by' => $user->id]);
        $run = ImportRun::factory()->forSource($source)->status(ImportRunStatus::Planning)->create(['started_by' => $user->id]);
        $vault = resolve(ImportVault::class);
        $inventory = new SourceInventory(ImportSourceKind::Dokploy, 'acme', '2026-12-05T10:00:00+00:00', $projects ?? [self::shop($values)], ['panel.example.com']);
        $vault->storeInventory($run, $inventory);
        $vault->storeValues($run, $values);
        $run->save();
        $run->plan = resolve(ImportPlans::class)->plan($run, new ImportChoices)->plan;
        $run->save();

        return $run->refresh();
    }

    public static function shop(SealedValues $values, bool $publicDatabase = true, bool $volume = false): SourceProject
    {
        $source = new ImportInventories;
        $source->values = $values;

        return ImportInventories::project('prj-shop', 'Shop', services: [
            new SourceService(
                ref: 'app-web',
                name: 'web',
                kind: SourceServiceKind::Image,
                image: new SourceImage('nginx@'.Projects::DIGEST),
                port: 80,
                volumes: $volume ? [new SourceVolume('uploads', '/data', SourceVolumeKind::Volume)] : [],
                domains: [new SourceDomain('shop.example.com')],
                variables: $source->variables(['DATABASE_URL' => 'postgresql://shop:source-db-password@shop-db-abc123:5432/shop', 'API_KEY' => self::SECRET]),
                hostnames: ['shop-web-abc123'],
            ),
        ], databases: [
            $source->postgres('db-shop', 'shop-db', ['shop-db-abc123'], databases: ['shop'], user: 'shop', url: self::SOURCE_URL, public: $publicDatabase, sizeBytes: 10_000_000),
        ]);
    }

    /** The one pending task of $type on $server, leased like launchroomd would. */
    public static function lease(Server $server): DaemonTask
    {
        return VolumeServices::lease($server, DaemonTaskType::DbImport);
    }

    /**
     * @param  array<string, mixed>  $dataImport
     */
    public static function succeed(Server $server, DaemonTask $task, array $dataImport): void
    {
        VolumeServices::finish($server, $task, 'succeeded', ['dataImport' => ['empty' => false, 'durationMs' => 100, ...$dataImport]]);
    }

    public static function fail(Server $server, DaemonTask $task, string $error): void
    {
        VolumeServices::finish($server, $task, 'failed', ['error' => $error]);

        if ($task->refresh()->status !== DaemonTaskStatus::Failed) {
            throw new RuntimeException('The task did not fail.');
        }
    }
}
