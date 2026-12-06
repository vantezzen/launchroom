<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Support;

/**
 * A hosted platform's API address and the sentences its failures get
 * (HostedApi).
 */
final readonly class HostedPlatform
{
    public function __construct(
        public string $label,
        /** Fixed API address, without a trailing slash. */
        public string $base,
        /** 401: the token isn't accepted. */
        public string $rejected,
        /** 403: the token can't read this. */
        public string $forbidden,
        /** The address is the dev replay server on the dev network ({@see DevApiHosts}). */
        public bool $privateNetwork = false,
    ) {}
}
