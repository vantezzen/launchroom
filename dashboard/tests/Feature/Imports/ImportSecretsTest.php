<?php

declare(strict_types=1);

use App\Data\Imports\ImportChoices;
use App\Data\Imports\NeedsYouAnswer;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceVariableReference;
use App\Data\Imports\SourceVolume;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\ReferencePart;
use App\Enums\Imports\SourceVolumeKind;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Services\Imports\ImportVault;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Tests\Support\ImportInventories;
use Tests\Support\Projects;

/*
| docs/25 §7, docs/09 R50: values read from a source or pasted by the user
| live only in the vault. Inventories, choices and plans carry refs, so
| their JSON, Inertia props, logs and stored rows never hold a value.
*/

/** @var list<string> */
const IMPORT_SECRETS = [
    'source-db-password',
    'sk_live_51HZsealed',
    'whsec_from_railway',
    'pasted-by-the-user',
    'railway-api-token',
    "line: file-secret\n",
];

/**
 * @return array{0: SourceInventory, 1: SealedValues, 2: ImportChoices}
 */
function isScenario(): array
{
    $source = new ImportInventories;
    $pg = $source->postgres('svc-pg', 'Postgres', ['postgres.railway.internal'], databases: ['railway'], password: 'source-db-password', url: 'postgresql://postgres:source-db-password@roundhouse.proxy.rlwy.net:41234/railway');
    $web = $source->app('svc-web', 'web', [
        $source->reference('DATABASE_URL', '${{Postgres.DATABASE_URL}}', 'postgresql://postgres:source-db-password@postgres.railway.internal:5432/railway', [
            new SourceVariableReference('${{Postgres.DATABASE_URL}}', ReferencePart::Url, 'DATABASE_URL', 'svc-pg'),
        ]),
        ...$source->variables(['STRIPE_SECRET_KEY' => 'sk_live_51HZsealed', 'STRIPE_WEBHOOK_SECRET' => 'whsec_from_railway', 'SEALED' => null]),
    ], overrides: ['domains' => [new SourceDomain('shop.example.com')], 'volumes' => [
        new SourceVolume('config', '/app/config.yml', SourceVolumeKind::File, $source->values->seal("line: file-secret\n")),
    ]]);
    $pasted = $source->values->seal('pasted-by-the-user');
    $inventory = ImportInventories::inventory(ImportSourceKind::Railway, [ImportInventories::project('rw', 'acme', [$web], [$pg])], ['.railway.internal']);
    $choices = new ImportChoices(answers: [new NeedsYouAnswer('value_unknown:svc-web:SEALED', NeedsYouChoice::ProvideValue, valueRef: $pasted)]);

    return [$inventory, $source->values, $choices];
}

function isAssertClean(string $text, string $where): void
{
    foreach (IMPORT_SECRETS as $secret) {
        expect(str_contains($text, trim($secret)))->toBeFalse("{$where} contains a source value");
    }
}

beforeEach(function (): void {
    Projects::useTestKek();
});

test('inventories, choices and plans serialize without a single value', function (): void {
    [$inventory, $values, $choices] = isScenario();
    $result = ImportPlanner::plan($inventory, $values, $choices, ImportInventories::context());

    // The plan really uses the values: they come back only through the vault.
    expect($result->plan->projects[0]->literals)->not->toBe([])
        ->and($result->values->reveal($result->plan->projects[0]->literals[0]->valueRef))->toBeString();

    isAssertClean($inventory->toJson(), 'the inventory');
    isAssertClean((string) json_encode($choices), 'the choices');
    isAssertClean($result->plan->toJson(), 'the plan');
    isAssertClean((string) json_encode($result->values), 'the vault as JSON');
    isAssertClean(print_r($result->plan->toArray(), true), 'the plan as an array');

    ob_start();
    var_dump($result->values);
    isAssertClean((string) ob_get_clean(), 'the vault in var_dump');

    expect(fn (): string => serialize($result->values))->toThrow(LogicException::class)
        ->and(json_encode($result->values))->toBe('{"values":'.count($result->values->refs()).'}');
});

test('Inertia props and log entries built from them carry no value', function (): void {
    [$inventory, $values, $choices] = isScenario();
    $result = ImportPlanner::plan($inventory, $values, $choices, ImportInventories::context());

    $response = Inertia::render('imports/review', ['inventory' => $inventory, 'plan' => $result->plan, 'choices' => $choices])
        ->toResponse(Request::create('/imports', 'GET', server: ['HTTP_X_INERTIA' => 'true']));
    isAssertClean((string) $response->getContent(), 'the Inertia response');

    $logged = '';
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged .= $event->message.json_encode($event->context);
    });
    Log::info('import planned', ['plan' => $result->plan->toArray(), 'inventory' => $inventory->toArray(), 'values' => $result->values]);

    expect($logged)->not->toBe('');
    isAssertClean($logged, 'the log entry');
});

test('the vault and the inventory are stored sealed on the run, and only the vault reveals them', function (): void {
    [$inventory, $values] = isScenario();
    $run = ImportRun::factory()->create();
    $vault = resolve(ImportVault::class);

    $vault->storeInventory($run, $inventory);
    $vault->storeValues($run, $values);
    $run->save();

    $row = (array) DB::table('import_runs')->where('id', $run->id)->first();
    isAssertClean((string) json_encode($row), 'the stored row');
    isAssertClean($run->fresh()?->toJson() ?? '', 'the run as JSON');

    $fresh = $run->fresh() ?? throw new RuntimeException('Run vanished.');
    expect($vault->inventory($fresh)?->toArray())->toBe($inventory->toArray())
        ->and($vault->values($fresh)->export())->toBe($values->export());

    $vault->purge($fresh);
    $fresh->save();
    expect($fresh->refresh()->vault)->toBeNull()
        ->and($fresh->purged_at)->not->toBeNull();
});

test('a source token is sealed, hidden and revealed only for a reader call', function (): void {
    $source = ImportSource::factory()->kind(ImportSourceKind::Railway)->create();
    $vault = resolve(ImportVault::class);
    $vault->storeToken($source, 'railway-api-token');
    $source->save();

    isAssertClean((string) json_encode((array) DB::table('import_sources')->where('id', $source->id)->first()), 'the stored source');
    isAssertClean($source->toJson(), 'the source as JSON');

    $connection = $vault->connection($source->refresh());
    expect($connection->token)->toBe('railway-api-token')
        ->and(fn (): string => serialize($connection))->toThrow(LogicException::class);

    ob_start();
    var_dump($connection);
    isAssertClean((string) ob_get_clean(), 'the connection in var_dump');

    $vault->forgetToken($source);
    $source->save();
    expect($source->refresh()->hasToken())->toBeFalse()
        ->and(fn () => $vault->connection($source))->toThrow(LogicException::class);
});

test('a SourceConnection prints its token redacted', function (): void {
    $connection = new SourceConnection(ImportSourceKind::Dokploy, 'railway-api-token', 'https://panel.example.com');

    expect(print_r($connection->__debugInfo(), true))->not->toContain('railway-api-token');
});
