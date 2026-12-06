<?php

declare(strict_types=1);

use App\Contracts\DnsResolver;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\ImportSourceKind;
use App\Services\Http\SystemDnsResolver;
use App\Services\Imports\Readers\Netlify\NetlifyReader;
use App\Services\Imports\Readers\SourceReader;
use App\Services\Imports\Readers\Vercel\VercelReader;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Support\RecordedSource;

/*
| The Vercel and Netlify readers against a real account, read only, to
| prove the documented shapes the fixtures are built from still hold.
| Skipped unless a token is passed in (an optional scope limits it to one
| team):
|
|   LR_LIVE_VERCEL_TOKEN [LR_LIVE_VERCEL_TEAM], LR_LIVE_NETLIFY_TOKEN [LR_LIVE_NETLIFY_TEAM]
*/

/**
 * @param  class-string<SourceReader>  $reader
 */
function liveHosted(string $reader, ImportSourceKind $kind, string $token, ?string $scope): void
{
    Http::swap(new Factory);
    app()->instance(DnsResolver::class, new SystemDnsResolver);
    $connection = new SourceConnection($kind, $token, scope: $scope === '' ? null : $scope);
    $values = new SealedValues;

    $account = resolve($reader)->verify($connection);
    $result = resolve($reader)->discover($connection, $values, RecordedSource::progress());

    expect($account->missing)->toBe([])
        ->and($result->isComplete())->toBeTrue('The account’s rate limit paused the reading; run it again later.');

    $inventory = $result->inventory;
    RecordedSource::secrets([$token])(json_encode($inventory?->toArray(), JSON_THROW_ON_ERROR));

    foreach ($inventory->projects ?? [] as $project) {
        foreach ($project->environments as $environment) {
            expect($environment)->toBeInstanceOf(SourceEnvironment::class);

            foreach ($environment->services as $service) {
                expect($service)->toBeInstanceOf(SourceService::class);

                foreach ($service->variables as $variable) {
                    expect($variable)->toBeInstanceOf(SourceVariable::class)
                        ->and($variable->readable ? $values->has($variable->value) : $variable->value === null)->toBeTrue("{$service->name}: {$variable->key}");
                }
            }

            foreach ($environment->databases as $database) {
                expect($database)->toBeInstanceOf(SourceDatabase::class)
                    ->and($database->access->url === null || $values->has($database->access->url))->toBeTrue();
            }
        }
    }
}

it('reads a real Vercel account', function (): void {
    liveHosted(VercelReader::class, ImportSourceKind::Vercel, (string) getenv('LR_LIVE_VERCEL_TOKEN'), (string) getenv('LR_LIVE_VERCEL_TEAM'));
})->skip(fn (): bool => getenv('LR_LIVE_VERCEL_TOKEN') === false, 'Set LR_LIVE_VERCEL_TOKEN (and LR_LIVE_VERCEL_TEAM) to read a Vercel account.');

it('reads a real Netlify account', function (): void {
    liveHosted(NetlifyReader::class, ImportSourceKind::Netlify, (string) getenv('LR_LIVE_NETLIFY_TOKEN'), (string) getenv('LR_LIVE_NETLIFY_TEAM'));
})->skip(fn (): bool => getenv('LR_LIVE_NETLIFY_TOKEN') === false, 'Set LR_LIVE_NETLIFY_TOKEN (and LR_LIVE_NETLIFY_TEAM) to read a Netlify account.');
