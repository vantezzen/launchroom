<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * One Postgres database of a `render.yaml`.
 */
final readonly class RenderYamlDatabase
{
    /**
     * @param  list<string>|null  $allowList  `ipAllowList[].source` CIDRs; null when the file doesn't set one (Render then allows every address)
     */
    public function __construct(
        public string $name,
        public ?string $databaseName = null,
        public ?string $user = null,
        public ?string $version = null,
        public ?array $allowList = null,
        public ?string $project = null,
        public ?string $environment = null,
    ) {}
}
