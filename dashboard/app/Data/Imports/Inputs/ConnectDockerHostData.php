<?php

declare(strict_types=1);

namespace App\Data\Imports\Inputs;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * POST imports/docker-hosts: read one of the team's servers as a plain
 * Docker host (D143, docs/25 §2.6). The server is looked up in the team.
 */
final class ConnectDockerHostData extends Data
{
    public function __construct(
        #[Regex(Grammar::PUBLIC_ID)]
        public string $server,
    ) {}
}
