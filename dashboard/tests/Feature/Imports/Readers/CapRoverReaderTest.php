<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintService;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\InferredLink;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\PlannedDomainItem;
use App\Data\Imports\PlannedProject;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVolume;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\LinkKind;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\CapRover\CapRoverReader;
use App\Services\Imports\Readers\SignsIn;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\ConfigFiles\CaptainDefinition;
use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Support\Facades\Http;
use Tests\Support\ImportInventories;
use Tests\Support\RecordedSource;

/*
| docs/25 §2.4: the CapRover reader against the recorded answers of the dev
| CapRover (tests/Fixtures/imports/caprover, seeded by dev/import-sources).
*/

/** Seeded values that must never leave the vault. */
const CAPROVER_SECRETS = ['Notes-pg-dev-3a9c7e15', 'Notes-redis-dev-6b1d4f82', 'dev-notes-session-5e2a9c7d1f0b', 'launchroom-dev-secret', 'caprover-test-session', 'Dev-captain-pass-1'];

function caproverConnection(string $token = 'caprover-test-session'): SourceConnection
{
    return new SourceConnection(ImportSourceKind::CapRover, $token, RecordedSource::CAPROVER_URL);
}

/**
 * @return array{SourceInventory, SealedValues, RecordedSource}
 */
function caproverInventory(?RecordedSource $source = null): array
{
    $source ??= RecordedSource::caprover();
    $values = new SealedValues;
    $result = resolve(CapRoverReader::class)->discover(caproverConnection(), $values, RecordedSource::progress());

    expect($result->isComplete())->toBeTrue()
        ->and($source->unmatched)->toBe([]);

    return [$result->inventory, $values, $source];
}

function caproverItem(SourceInventory $inventory, string $name): SourceService|SourceDatabase
{
    foreach ($inventory->projects as $project) {
        foreach ($project->environments as $environment) {
            foreach ([...$environment->services, ...$environment->databases] as $item) {
                if ($item->name === $name) {
                    return $item;
                }
            }
        }
    }

    throw new RuntimeException("No app {$name}");
}

/** CapRover's answer shape with another status (HTTP 200, as CapRover always answers). */
function caproverStatus(int $status, string $description): Closure
{
    return fn () => Http::response(['status' => $status, 'description' => $description, 'data' => (object) []]);
}

it('is registered for CapRover and signs in instead of taking a token', function (): void {
    expect(resolve(SourceReaderRegistry::class)->for(ImportSourceKind::CapRover))->toBeInstanceOf(CapRoverReader::class)
        ->and(resolve(CapRoverReader::class))->toBeInstanceOf(SignsIn::class);
});

it('signs in with the password and keeps only the session', function (): void {
    $source = RecordedSource::caprover();

    $session = resolve(CapRoverReader::class)->signIn(caproverConnection('Dev-captain-pass-1'), '123456');

    expect($session)->toStartWith('scrubbed-')
        ->and($source->unmatched)->toBe([]);

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/api/v2/login')
        && $request['password'] === 'Dev-captain-pass-1'
        && $request['otpToken'] === '123456'
        && $request->header('x-namespace') === ['captain']);
});

it('says what is wrong with a sign-in', function (int $status, SourceFailureReason $reason, string $message): void {
    RecordedSource::caprover()->answer('/login', caproverStatus($status, 'no'));

    expect(fn () => resolve(CapRoverReader::class)->signIn(caproverConnection('wrong-password')))
        ->toThrow(function (SourceReaderFailed $e) use ($reason, $message): void {
            expect($e->reason)->toBe($reason)
                ->and($e->getMessage())->toContain($message)
                ->and($e->getMessage())->not->toContain('wrong-password');
        });
})->with([
    'wrong password' => [1105, SourceFailureReason::Unauthorized, 'didn’t accept this password'],
    'two-factor code needed' => [1114, SourceFailureReason::Unauthorized, 'Two-factor authentication is on'],
    'backing off' => [1113, SourceFailureReason::RateLimited, 'Wait 30 seconds'],
]);

it('verifies the session with the root domain as the account', function (): void {
    $source = RecordedSource::caprover();

    $account = resolve(CapRoverReader::class)->verify(caproverConnection());

    expect($account->name)->toBe('caprover.example.test')
        ->and($account->missing)->toBe([])
        ->and($source->unmatched)->toBe([]);

    Http::assertSent(fn ($request): bool => $request->header('x-captain-auth') === ['caprover-test-session']);
});

it('asks to reconnect when the session ended', function (): void {
    RecordedSource::caprover()->answer('/user/system/info', caproverStatus(1106, 'Auth token corrupted'));

    expect(fn () => resolve(CapRoverReader::class)->verify(caproverConnection()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect([$e->reason, $e->getMessage()])->toBe([SourceFailureReason::Unauthorized, 'CapRover’s session for launchroom ended (sessions last 20 days, and a new password ends them). Reconnect with the dashboard password.']);
        });
});

it('refuses an address that isn’t CapRover', function (): void {
    RecordedSource::caprover()->answer('/user/system/info', fn () => Http::response('<html>hello</html>', 200, ['Content-Type' => 'text/html']));

    expect(fn () => resolve(CapRoverReader::class)->verify(caproverConnection()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::UnexpectedResponse);
        });
});

it('reads the apps of the notes project', function (): void {
    [$inventory, $values, $source] = caproverInventory();

    expect($source->requests)->toHaveCount(3)
        ->and($inventory->source)->toBe(ImportSourceKind::CapRover)
        ->and($inventory->account)->toBe('caprover.example.test')
        ->and(array_map(fn (SourceProject $project): string => $project->name, $inventory->projects))->toBe(['notes'])
        ->and($inventory->sourceHosts)->toBe(['captain.caprover.example.test', '.caprover.example.test']);

    $web = caproverItem($inventory, 'notes-web');
    expect($web)->toBeInstanceOf(SourceService::class)
        ->and([$web->kind, $web->image?->reference, $web->port, $web->replicas])->toBe([SourceServiceKind::Image, 'traefik/whoami:v1.11.0', 80, 1])
        ->and($web->hostnames)->toBe(['notes-web', 'srv-captain--notes-web'])
        ->and(array_map(fn (SourceDomain $domain): array => [$domain->hostname, $domain->generated], $web->domains))->toBe([
            ['notes-web.caprover.example.test', true], ['notes.example.com', false], ['www.notes.example.com', false],
        ])
        ->and(array_map(fn (SourceVolume $volume): array => [$volume->name, $volume->mountPath, $volume->kind], $web->volumes))->toBe([
            ['notes-uploads', '/app/uploads', SourceVolumeKind::Volume], ['/srv/notes-media', '/app/media', SourceVolumeKind::Bind],
        ])
        ->and(array_map(fn (SourceVariable $variable): string => $variable->key, $web->variables))->toBe(['DATABASE_URL', 'REDIS_URL', 'SESSION_SECRET', 'APP_ENV'])
        ->and($values->reveal($web->variables[0]->value))->toBe('postgres://notes:Notes-pg-dev-3a9c7e15@srv-captain--notes-db:5432/notes');

    $worker = caproverItem($inventory, 'notes-worker');
    expect([$worker->kind, $worker->git?->provider, $worker->git?->repository, $worker->git?->branch, $worker->git?->rootDirectory, $worker->replicas, $worker->port])
        ->toBe([SourceServiceKind::Worker, 'git', 'http://git-fixtures:8080/node-hello.git', 'main', '', 2, null])
        ->and($worker->build?->builder)->toBe(SourceBuilder::Auto);

    $db = caproverItem($inventory, 'notes-db');
    expect($db)->toBeInstanceOf(SourceDatabase::class)
        ->and([$db->engine, $db->version, $db->databases, $db->users[0]->name, $db->access->public, $db->access->unlock])
        ->toBe([SourceDatabaseEngine::Postgres, '17', ['notes'], 'notes', true, null])
        ->and($db->hostnames)->toBe(['notes-db', 'srv-captain--notes-db', 'captain.caprover.example.test:5435'])
        ->and($values->reveal($db->access->url))->toBe('postgresql://notes:Notes-pg-dev-3a9c7e15@captain.caprover.example.test:5435/notes');

    $cache = caproverItem($inventory, 'notes-cache');
    expect([$cache->engine, $cache->access->public, $cache->access->unlock])->toBe([SourceDatabaseEngine::Redis, false, DataUnlock::CapRoverPortMapping]);

    RecordedSource::secrets(CAPROVER_SECRETS)(json_encode($inventory->toArray(), JSON_THROW_ON_ERROR));
});

it('reads what CapRover does that launchroom doesn’t carry over', function (): void {
    $source = RecordedSource::caprover();
    $definitions = $source->fixture('appDefinitions.json');

    foreach ($definitions['data']['appDefinitions'] as &$app) {
        if ($app['appName'] === 'notes-web') {
            $app['httpAuth'] = ['user' => 'admin', 'passwordHashed' => 'x'];
            $app['customNginxConfig'] = 'location /x {}';
            $app['redirectDomain'] = 'notes.example.com';
            $app['ports'] = [['containerPort' => 9000, 'hostPort' => 9000]];
        }

        if ($app['appName'] === 'notes-worker') {
            // Deployed from the CLI: CapRover built the image and names no repository.
            unset($app['appPushWebhook']);
            $app['versions'][] = ['version' => 1, 'deployedImageName' => 'img-captain-notes-worker:1', 'timeStamp' => '2026-12-07T09:00:00Z'];
            $app['deployedVersion'] = 1;
        }
    }

    $source->answer('/user/apps/appDefinitions', fn () => Http::response($definitions));
    [$inventory] = caproverInventory($source);

    $web = caproverItem($inventory, 'notes-web');
    expect(array_map(fn (SourceUnsupported $note): UnsupportedFeature => $note->kind, $web->unsupported))->toBe([UnsupportedFeature::BasicAuth, UnsupportedFeature::Middleware, UnsupportedFeature::Other])
        ->and(array_map(fn (SourceDomain $domain): ?string => $domain->redirectTo, $web->domains))->toBe([null, null, 'notes.example.com']);

    $worker = caproverItem($inventory, 'notes-worker');
    expect([$worker->git?->provider, $worker->git?->repository])->toBe([CapRoverReader::PROVIDER, 'notes-worker']);
});

it('builds with the captain-definition read from the repository', function (): void {
    [$inventory, $values] = caproverInventory();
    $reader = resolve(CapRoverReader::class);
    $worker = caproverItem($inventory, 'notes-worker');

    expect($reader->repositoryFiles($worker))->toBe(['captain-definition']);

    $reader->applyRepositoryFiles($inventory, $values, 'notes-worker', ['captain-definition' => '{"schemaVersion": 2, "dockerfilePath": "./docker/Dockerfile.worker"}']);
    expect([$worker->build?->builder, $worker->build?->dockerfile])->toBe([SourceBuilder::Dockerfile, 'docker/Dockerfile.worker']);

    $reader->applyRepositoryFiles($inventory, $values, 'notes-worker', ['captain-definition' => '{"schemaVersion": 2, "templateId": "node/18"}']);
    $reader->applyRepositoryFiles($inventory, $values, 'notes-worker', ['captain-definition' => '{"schemaVersion": 2, "templateId": "node/20"}']);
    expect($worker->build?->builder)->toBe(SourceBuilder::Auto)
        ->and(array_map(fn (SourceUnsupported $note): string => $note->detail, $worker->unsupported))->toBe(['CapRover generated its Dockerfile from the template node/20; launchroom detects how to build it instead.']);

    $reader->applyRepositoryFiles($inventory, $values, 'notes-worker', ['captain-definition' => '{"schemaVersion": 1}']);
    expect($inventory->warnings)->toContain('captain-definition isn’t schema version 2, so launchroom doesn’t read it.');
});

it('parses captain-definition files', function (string $text, ?string $dockerfile, bool $inline, ?string $image, ?string $template): void {
    $definition = CaptainDefinition::parse($text);

    expect([$definition->dockerfile, $definition->inlineDockerfile, $definition->imageName, $definition->templateId])->toBe([$dockerfile, $inline, $image, $template]);
})->with([
    'Dockerfile' => ['{"schemaVersion":2,"dockerfilePath":"./Dockerfile"}', 'Dockerfile', false, null, null],
    'nested' => ['{"schemaVersion":"2","dockerfilePath":"./docker/../build/Dockerfile"}', 'build/Dockerfile', false, null, null],
    'outside the context' => ['{"schemaVersion":2,"dockerfilePath":"../Dockerfile"}', null, false, null, null],
    'inline' => ['{"schemaVersion":2,"dockerfileLines":["FROM node:20"]}', null, true, null, null],
    'image' => ['{"schemaVersion":2,"imageName":"nginx:1.27"}', null, false, 'nginx:1.27', null],
    'template' => ['{"schemaVersion":2,"templateId":"php/8.3"}', null, false, null, 'php/8.3'],
]);

it('refuses invalid captain-definition files', function (string $text): void {
    expect(fn (): CaptainDefinition => CaptainDefinition::parse($text))->toThrow(ConfigFileInvalid::class);
})->with(['not json' => ['{'], 'a list' => ['[]'], 'version 1' => ['{"schemaVersion":1}'], 'too large' => [str_repeat(' ', 70000)]]);

it('plans the notes project with its data copied over the mapped port', function (): void {
    [$inventory, $values] = caproverInventory();

    $result = ImportPlanner::plan($inventory, $values, new ImportChoices, ImportInventories::context());
    $plan = $result->plan;

    expect(array_map(fn (PlannedProject $project): string => $project->name, $plan->projects))->toBe(['notes']);
    $keys = array_map(fn (BlueprintService $service): string => $service->key, $plan->projects[0]->blueprint->services);
    expect($keys)->toContain('notes-web', 'notes-worker', 'notes-db', 'notes-cache');

    $data = array_values(array_filter($plan->data, fn (PlannedDataItem $item): bool => $item->source === 'notes-db'));
    expect(array_map(fn (PlannedDataItem $item): array => [$item->sourceDatabase, $item->path], $data))->toBe([['notes', DataPath::Url]])
        ->and($result->values->reveal($data[0]->urlRef))->toBe('postgresql://notes:Notes-pg-dev-3a9c7e15@captain.caprover.example.test:5435/notes');

    // DATABASE_URL names the database by its pre-1.15 service name.
    $links = array_values(array_filter($plan->links, fn (InferredLink $link): bool => $link->to === 'notes-db'));
    expect(array_map(fn (InferredLink $link): LinkKind => $link->kind, $links))->toBe([LinkKind::Hostname]);

    $questions = array_map(fn (NeedsYouQuestion $question): string => $question->id, $plan->questions);
    expect($questions)->toContain('pick_repository:notes-worker', 'volume_data:notes-web:/app/uploads')
        ->and(array_map(fn (PlannedDomainItem $domain): string => $domain->hostname, $plan->domains))->toContain('notes.example.com')
        ->and(array_map(fn (PlannedDomainItem $domain): string => $domain->hostname, $plan->domains))->not->toContain('notes-web.caprover.example.test');

    RecordedSource::secrets(CAPROVER_SECRETS)(json_encode($plan->toArray(), JSON_THROW_ON_ERROR));
});
