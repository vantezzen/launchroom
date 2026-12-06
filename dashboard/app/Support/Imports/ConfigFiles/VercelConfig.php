<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * What launchroom reads from a `vercel.json` (VercelJson::parse).
 */
final readonly class VercelConfig
{
    /**
     * @param  list<array{path: string, schedule: string}>  $crons
     * @param  list<PathRule>  $redirects
     * @param  list<PathRule>  $rewrites
     * @param  list<HeaderRule>  $headers
     * @param  array<string, string|null>  $functions  file pattern => runtime (null: the framework's Node.js runtime)
     * @param  list<string>  $notes  what was cut or can't be read, one sentence each
     */
    public function __construct(
        public array $crons = [],
        public array $redirects = [],
        public array $rewrites = [],
        public array $headers = [],
        public array $functions = [],
        public ?string $framework = null,
        public ?string $buildCommand = null,
        public ?string $installCommand = null,
        public ?string $outputDirectory = null,
        /** Legacy `routes` (src/dest pairs): read only to say they aren't imported. */
        public int $legacyRoutes = 0,
        public array $notes = [],
    ) {}
}
