<?php

declare(strict_types=1);

use App\Contracts\DnsResolver;
use App\Enums\Imports\ImportSourceKind;
use App\Services\Http\SystemDnsResolver;
use App\Services\Imports\Readers\Heroku\HerokuReader;
use App\Services\Imports\Readers\Render\RenderReader;
use App\Services\Imports\Readers\SourceReader;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Support\RecordedSource;

/*
| The Heroku and Render readers against a real account, to prove the
| fixtures built from the documentation still match what the APIs answer.
| Read only. Skipped unless a token is passed in:
|
|   LR_LIVE_HEROKU_TOKEN   a direct authorization with the read-protected scope
|   LR_LIVE_RENDER_KEY     a Render API key (Read only is enough)
|   LR_LIVE_RENDER_WORKSPACE (optional) a workspace id to limit the reading to
*/

/**
 * @param  class-string<SourceReader>  $reader
 */
function liveHostedReads(string $reader, ImportSourceKind $kind, string $token, ?string $scope = null): void
{
    Http::swap(new Factory);
    app()->instance(DnsResolver::class, new SystemDnsResolver);
    $connection = new SourceConnection($kind, $token, scope: $scope);

    $account = resolve($reader)->verify($connection);
    $values = new SealedValues;
    $result = resolve($reader)->discover($connection, $values, RecordedSource::progress());
    $json = json_encode($result->inventory?->toArray(), JSON_THROW_ON_ERROR);

    expect($account->missing)->toBe([])
        ->and($result->isComplete())->toBeTrue()
        ->and(str_contains($json, $token))->toBeFalse();

    // Every value went into the vault: none of them appears in the inventory.
    foreach ($values->refs() as $ref) {
        $value = (string) $values->reveal($ref);

        if (strlen($value) >= 12) {
            expect(str_contains($json, $value))->toBeFalse("A value of {$ref} is in the inventory.");
        }
    }
}

it('reads a real Heroku account', function (): void {
    liveHostedReads(HerokuReader::class, ImportSourceKind::Heroku, (string) getenv('LR_LIVE_HEROKU_TOKEN'));
})->skip(fn (): bool => getenv('LR_LIVE_HEROKU_TOKEN') === false, 'Set LR_LIVE_HEROKU_TOKEN to read a real Heroku account.');

it('reads a real Render workspace', function (): void {
    $workspace = getenv('LR_LIVE_RENDER_WORKSPACE');
    liveHostedReads(RenderReader::class, ImportSourceKind::Render, (string) getenv('LR_LIVE_RENDER_KEY'), $workspace === false ? null : $workspace);
})->skip(fn (): bool => getenv('LR_LIVE_RENDER_KEY') === false, 'Set LR_LIVE_RENDER_KEY to read a real Render workspace.');
