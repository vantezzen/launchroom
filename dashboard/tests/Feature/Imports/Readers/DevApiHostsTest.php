<?php

declare(strict_types=1);

use App\Contracts\DnsResolver;
use App\Enums\Imports\ImportSourceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Heroku\HerokuReader;
use App\Services\Imports\Readers\Netlify\NetlifyReader;
use App\Services\Imports\Readers\Render\RenderReader;
use App\Services\Imports\Readers\Vercel\VercelReader;
use App\Support\Imports\SourceConnection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
| The dev replay server (dev/import-sources/replay) answers the hosted
| platforms' APIs in local development only. Anywhere else the setting is
| ignored and the readers call the official address.
*/

beforeEach(function (): void {
    config(['launchroom.imports.dev_replay_url' => 'http://launchroom-dev-src-replay:8080']);
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $hostname): array
        {
            return [$hostname === 'launchroom-dev-src-replay' ? '192.168.147.30' : '93.184.216.34'];
        }
    });
    $this->requested = [];
    Http::fake(function (Request $request) {
        $this->requested[] = $request->url();

        return Http::response('', 401);
    });
});

/**
 * @param  class-string  $reader
 */
function devHostsVerify(string $reader, ImportSourceKind $kind): void
{
    try {
        resolve($reader)->verify(new SourceConnection($kind, 'dev-token'));
    } catch (SourceReaderFailed) {
        // 401 from the fake: only where the request went matters.
    }
}

test('outside local development the readers ignore the replay address and call the official API', function (string $reader, ImportSourceKind $kind, string $official): void {
    app()->detectEnvironment(static fn (): string => 'production');

    devHostsVerify($reader, $kind);

    expect($this->requested)->not->toBeEmpty()
        ->and(array_filter($this->requested, static fn (string $url): bool => ! str_starts_with($url, $official)))->toBe([]);
})->with([
    'heroku' => [HerokuReader::class, ImportSourceKind::Heroku, 'https://api.heroku.com/'],
    'vercel' => [VercelReader::class, ImportSourceKind::Vercel, 'https://api.vercel.com/'],
    'netlify' => [NetlifyReader::class, ImportSourceKind::Netlify, 'https://api.netlify.com/api/v1/'],
    'render' => [RenderReader::class, ImportSourceKind::Render, 'https://api.render.com/v1/'],
]);

test('in local development the readers call the replay server on the dev network', function (string $reader, ImportSourceKind $kind, string $replay): void {
    app()->detectEnvironment(static fn (): string => 'local');

    devHostsVerify($reader, $kind);

    expect($this->requested)->not->toBeEmpty()
        ->and(array_filter($this->requested, static fn (string $url): bool => ! str_starts_with($url, $replay)))->toBe([]);
})->with([
    'heroku' => [HerokuReader::class, ImportSourceKind::Heroku, 'http://launchroom-dev-src-replay:8080/heroku/'],
    'vercel' => [VercelReader::class, ImportSourceKind::Vercel, 'http://launchroom-dev-src-replay:8080/vercel/'],
    'netlify' => [NetlifyReader::class, ImportSourceKind::Netlify, 'http://launchroom-dev-src-replay:8080/netlify/'],
    'render' => [RenderReader::class, ImportSourceKind::Render, 'http://launchroom-dev-src-replay:8080/render/'],
]);
