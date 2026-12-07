<?php

declare(strict_types=1);

use App\Enums\Imports\ImportRunStatus;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Services\Imports\ImportVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ImportRuns;
use Tests\Support\Projects;
use Tests\Support\RecordedSource;

/*
| docs/25 §2.4: CapRover has no API keys. Connecting signs in once with the
| dashboard password (and a two-factor code); launchroom keeps only the
| session CapRover hands back, never the password or the code.
*/

beforeEach(function (): void {
    Projects::useTestKek();
});

const CRC_PASSWORD = 'Dev-captain-pass-1';

test('connecting signs in and stores the session, never the password', function (): void {
    [, , , $owner] = ImportRuns::team();
    RecordedSource::caprover();

    $this->actingAs($owner)->post(route('imports.sources.store'), [
        'kind' => 'caprover', 'token' => CRC_PASSWORD, 'code' => '123456', 'baseUrl' => RecordedSource::CAPROVER_URL,
    ])->assertSessionHasNoErrors();

    $source = ImportSource::query()->sole();
    $run = ImportRun::query()->sole();

    expect(resolve(ImportVault::class)->connection($source)->token)->toBe('scrubbed-2')
        ->and($source->account)->toBe('caprover.example.test')
        ->and($source->label)->toBe('CapRover (caprover.example.test)')
        ->and($run->status)->toBe(ImportRunStatus::Planning);

    foreach (['import_sources', 'import_runs', 'audit_events'] as $table) {
        expect(json_encode(DB::table($table)->get()))->not->toContain(CRC_PASSWORD)->not->toContain('123456');
    }

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/api/v2/login') && $request['otpToken'] === '123456');
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/user/system/info') && $request->header('x-captain-auth') === ['scrubbed-2']);
    Http::assertNotSent(fn ($request): bool => ! str_ends_with($request->url(), '/api/v2/login') && $request->header('x-captain-auth') === [CRC_PASSWORD]);
});

test('a wrong password is an error on the password field', function (): void {
    [, , , $owner] = ImportRuns::team();
    RecordedSource::caprover()->answer('/login', fn () => Http::response(['status' => 1105, 'description' => 'Invalid credentials', 'data' => (object) []]));

    $this->actingAs($owner)->post(route('imports.sources.store'), [
        'kind' => 'caprover', 'token' => 'not-the-password', 'baseUrl' => RecordedSource::CAPROVER_URL,
    ])->assertSessionHasErrors(['token' => 'CapRover didn’t accept this password. Use the password you sign in to the CapRover dashboard with.']);

    expect(ImportSource::query()->count())->toBe(0);
});

test('a two-factor code is digits only', function (): void {
    [, , , $owner] = ImportRuns::team();

    $this->actingAs($owner)->post(route('imports.sources.store'), [
        'kind' => 'caprover', 'token' => CRC_PASSWORD, 'code' => 'abc', 'baseUrl' => RecordedSource::CAPROVER_URL,
    ])->assertSessionHasErrors('code');
});

test('reconnecting signs in again and keeps the new session', function (): void {
    [, , , $owner] = ImportRuns::team();
    RecordedSource::caprover();
    $this->actingAs($owner)->post(route('imports.sources.store'), [
        'kind' => 'caprover', 'token' => CRC_PASSWORD, 'baseUrl' => RecordedSource::CAPROVER_URL, 'keep' => true,
    ])->assertSessionHasNoErrors();
    $source = ImportSource::query()->sole();
    resolve(ImportVault::class)->storeToken($source, 'old-session');
    $source->save();

    $this->actingAs($owner)->put(route('imports.sources.token', $source), ['token' => CRC_PASSWORD])->assertSessionHasNoErrors();

    expect(resolve(ImportVault::class)->connection($source->refresh())->token)->toBe('scrubbed-2');
});
