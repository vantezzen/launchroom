<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Support;

use App\Enums\Imports\ImportSourceKind;
use App\Services\Http\SafeHttpClient;
use Illuminate\Support\Facades\Log;

/**
 * Local development only: the hosted platforms' API addresses answered by
 * the dev replay server (dev/import-sources/replay) instead of the real
 * APIs, so the Heroku, Vercel, Netlify and Render readers run end to end
 * without live accounts. Configured by `launchroom.imports.dev_replay_url`
 * (each platform at `<url>/<kind>`) and honoured only when the app runs
 * with APP_ENV=local; anywhere else
 * the official address is used and the setting is logged as refused. The
 * replay server lives on the dev network, so its address is reached with
 * the private-network override.
 */
final class DevApiHosts
{
    /** The API address for $kind: the dev replay server's, or $official. */
    public static function base(ImportSourceKind $kind, string $official): string
    {
        return self::override($kind) ?? $official;
    }

    /** $platform, at the dev replay server when $kind's API is replayed there. */
    public static function platform(ImportSourceKind $kind, HostedPlatform $platform): HostedPlatform
    {
        $override = self::override($kind);

        return $override === null ? $platform : new HostedPlatform($platform->label, $override, $platform->rejected, $platform->forbidden, privateNetwork: true);
    }

    /** $http, allowed onto the dev network when $kind's API is replayed there. */
    public static function client(SafeHttpClient $http, ImportSourceKind $kind): SafeHttpClient
    {
        return self::override($kind) === null ? $http : $http->withPrivateNetwork();
    }

    private static function override(ImportSourceKind $kind): ?string
    {
        $url = config('launchroom.imports.dev_replay_url');

        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        if (! app()->environment('local')) {
            Log::warning('A dev replay server for hosted import sources is configured outside local development; the official API is used.', ['source' => $kind->value]);

            return null;
        }

        return rtrim(trim($url), '/').'/'.$kind->value;
    }
}
