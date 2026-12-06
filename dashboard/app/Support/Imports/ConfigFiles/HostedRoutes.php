<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

use App\Data\Imports\SourceUnsupported;

/**
 * HostedRouting's answer: what carries over and what is a note.
 */
final readonly class HostedRoutes
{
    /**
     * @param  array<string, string>  $redirects  hostname => the hostname it sends every path to
     * @param  array<string, string>  $headers  response headers for every domain of the site
     * @param  list<SourceUnsupported>  $unsupported
     */
    public function __construct(
        public array $redirects = [],
        public array $headers = [],
        public array $unsupported = [],
    ) {}
}
