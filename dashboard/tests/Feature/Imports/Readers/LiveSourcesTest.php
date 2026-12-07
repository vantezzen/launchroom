<?php

declare(strict_types=1);

use App\Contracts\DnsResolver;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceSchedule;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVolume;
use App\Enums\Imports\ImportSourceKind;
use App\Services\Http\SystemDnsResolver;
use App\Services\Imports\Readers\CapRover\CapRoverReader;
use App\Services\Imports\Readers\Coolify\CoolifyReader;
use App\Services\Imports\Readers\Dokploy\DokployReader;
use App\Services\Imports\Readers\Portainer\PortainerReader;
use App\Services\Imports\Readers\SourceReader;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Support\RecordedSource;

/*
| The readers against the running dev Dokploy and Coolify (make
| up-import-sources), to prove the recorded fixtures still match what the
| panels answer. Skipped unless the panels' addresses and tokens are passed
| in (dev/import-sources/.state/*.env):
|
|   LR_LIVE_DOKPLOY_URL, LR_LIVE_DOKPLOY_KEY, LR_LIVE_COOLIFY_URL, LR_LIVE_COOLIFY_TOKEN,
|   LR_LIVE_CAPROVER_URL, LR_LIVE_CAPROVER_PASSWORD, LR_LIVE_PORTAINER_URL, LR_LIVE_PORTAINER_KEY
*/

/**
 * What a source holds, by name: environments, services with their kind,
 * variable keys, domains and tasks, databases with engine, version and
 * logical databases. Ids and values are left out.
 *
 * @return array<string, mixed>
 */
function liveShape(SourceInventory $inventory): array
{
    $shape = [];

    foreach ($inventory->projects as $project) {
        foreach ($project->environments as $environment) {
            $shape[$project->name][$environment->name] = [
                'production' => $environment->isProduction,
                'shared' => array_map(fn (SourceVariable $variable): string => $variable->key, $environment->sharedVariables),
                'services' => array_map(fn (SourceService $service): array => [
                    $service->name,
                    $service->kind->value,
                    array_map(fn (SourceVariable $variable): array => [$variable->key, $variable->readable, count($variable->references)], $service->variables),
                    // Generated domains carry the host's public address, which the fixtures scrubbed.
                    array_map(fn (SourceDomain $domain): array => [$domain->generated ? 'generated' : $domain->hostname, $domain->www, $domain->redirectTo], $service->domains),
                    array_map(fn (SourceSchedule $task): array => [$task->name, $task->cron], $service->tasks),
                    array_map(fn (SourceVolume $volume): array => [$volume->mountPath, $volume->kind->value], $service->volumes),
                ], $environment->services),
                'databases' => array_map(fn (SourceDatabase $database): array => [$database->name, $database->engine->value, $database->version, $database->databases, $database->access->public, count($database->access->backups)], $environment->databases),
            ];
        }
    }

    return $shape;
}

/**
 * @param  class-string<SourceReader>  $reader
 * @param  Closure(): RecordedSource  $recorded
 */
function liveMatchesRecorded(string $reader, ImportSourceKind $kind, string $url, string $token, Closure $recorded, string $recordedUrl): void
{
    $recorded();
    $fixture = resolve($reader)->discover(new SourceConnection($kind, 'recorded', $recordedUrl), new SealedValues, RecordedSource::progress())->inventory;

    Http::swap(new Factory);
    app()->instance(DnsResolver::class, new SystemDnsResolver);
    $connection = new SourceConnection($kind, $token, rtrim($url, '/'), allowPrivateNetwork: true);

    $account = resolve($reader)->verify($connection);
    $live = resolve($reader)->discover($connection, new SealedValues, RecordedSource::progress());

    expect($account->missing)->toBe([])
        ->and($live->isComplete())->toBeTrue()
        ->and(liveShape($live->inventory))->toBe(liveShape($fixture));
}

it('reads the dev Dokploy like its fixtures', function (): void {
    liveMatchesRecorded(DokployReader::class, ImportSourceKind::Dokploy, (string) getenv('LR_LIVE_DOKPLOY_URL'), (string) getenv('LR_LIVE_DOKPLOY_KEY'), RecordedSource::dokploy(...), RecordedSource::DOKPLOY_URL);
})->skip(fn (): bool => getenv('LR_LIVE_DOKPLOY_URL') === false, 'Set LR_LIVE_DOKPLOY_URL and LR_LIVE_DOKPLOY_KEY to read the dev Dokploy.');

it('reads the dev Coolify like its fixtures', function (): void {
    liveMatchesRecorded(CoolifyReader::class, ImportSourceKind::Coolify, (string) getenv('LR_LIVE_COOLIFY_URL'), (string) getenv('LR_LIVE_COOLIFY_TOKEN'), RecordedSource::coolify(...), RecordedSource::COOLIFY_URL);
})->skip(fn (): bool => getenv('LR_LIVE_COOLIFY_URL') === false, 'Set LR_LIVE_COOLIFY_URL and LR_LIVE_COOLIFY_TOKEN to read the dev Coolify.');

it('signs in to the dev CapRover and reads it like its fixtures', function (): void {
    $url = rtrim((string) getenv('LR_LIVE_CAPROVER_URL'), '/');
    app()->instance(DnsResolver::class, new SystemDnsResolver);
    // CapRover has no API keys: the password signs in once, the session reads.
    $session = resolve(CapRoverReader::class)->signIn(new SourceConnection(ImportSourceKind::CapRover, (string) getenv('LR_LIVE_CAPROVER_PASSWORD'), $url, allowPrivateNetwork: true));

    liveMatchesRecorded(CapRoverReader::class, ImportSourceKind::CapRover, $url, $session, RecordedSource::caprover(...), RecordedSource::CAPROVER_URL);
})->skip(fn (): bool => getenv('LR_LIVE_CAPROVER_URL') === false, 'Set LR_LIVE_CAPROVER_URL and LR_LIVE_CAPROVER_PASSWORD to read the dev CapRover.');

it('reads the dev Portainer like its fixtures', function (): void {
    liveMatchesRecorded(PortainerReader::class, ImportSourceKind::Portainer, (string) getenv('LR_LIVE_PORTAINER_URL'), (string) getenv('LR_LIVE_PORTAINER_KEY'), RecordedSource::portainer(...), RecordedSource::PORTAINER_URL);
})->skip(fn (): bool => getenv('LR_LIVE_PORTAINER_URL') === false, 'Set LR_LIVE_PORTAINER_URL and LR_LIVE_PORTAINER_KEY to read the dev Portainer.');
