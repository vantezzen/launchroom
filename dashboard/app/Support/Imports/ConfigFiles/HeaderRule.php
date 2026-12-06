<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * Response headers a hosted platform's config file sets for a path pattern
 * (`vercel.json` `headers`, Netlify `[[headers]]` and `_headers`).
 */
final readonly class HeaderRule
{
    /**
     * @param  array<string, string>  $headers  name as written => value (repeated names joined with ", ")
     */
    public function __construct(
        public string $path,
        public array $headers,
        /** The rule only applies under conditions (`has`/`missing`). */
        public bool $conditional = false,
    ) {}

    /** The rule covers every path of the site (`/*`, `/(.*)`, `/:path*`). */
    public function everyPath(): bool
    {
        $path = preg_replace('#^https?://[^/]+#i', '', $this->path) ?? $this->path;

        return in_array($path, ['/*', '/**', '/(.*)', '/:path*', '/:path(.*)', '/:splat*'], true);
    }
}
