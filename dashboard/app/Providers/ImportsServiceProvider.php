<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Imports\Readers\Coolify\CoolifyReader;
use App\Services\Imports\Readers\Dokploy\DokployReader;
use App\Services\Imports\Readers\Heroku\HerokuReader;
use App\Services\Imports\Readers\Netlify\NetlifyReader;
use App\Services\Imports\Readers\Railway\RailwayReader;
use App\Services\Imports\Readers\Render\RenderReader;
use App\Services\Imports\Readers\SourceReader;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Services\Imports\Readers\Vercel\VercelReader;
use Illuminate\Support\ServiceProvider;

/**
 * Wiring for project imports (D134, docs/25): the source readers the
 * registry knows.
 */
final class ImportsServiceProvider extends ServiceProvider
{
    /**
     * One reader class per supported source kind.
     *
     * @var list<class-string<SourceReader>>
     */
    public const array READERS = [DokployReader::class, CoolifyReader::class, RailwayReader::class, HerokuReader::class, RenderReader::class, VercelReader::class, NetlifyReader::class];

    public function register(): void
    {
        $this->app->tag(self::READERS, SourceReaderRegistry::TAG);
    }
}
