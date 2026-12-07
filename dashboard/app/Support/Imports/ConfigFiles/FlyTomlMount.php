<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * One `[[mounts]]` entry of a fly.toml.
 */
final readonly class FlyTomlMount
{
    /**
     * @param  list<string>  $processes  the groups that mount it ([] for every group)
     */
    public function __construct(
        public string $source,
        public string $destination,
        public array $processes = [],
    ) {}
}
