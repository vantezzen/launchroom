<?php

declare(strict_types=1);

namespace App\Actions\Variables;

use App\Models\Deployment;
use App\Queries\MissingRequiredSecrets;

/**
 * After the build, before the release command or a workload runs: stops a
 * deployment whose build asks for secrets its variables don't have, with a
 * message that says what to add, instead of a crash loop. The check before
 * the build reads App\Queries\MissingRequiredSecrets directly (D118).
 */
final readonly class CheckRequiredSecrets
{
    public function __construct(
        private MissingRequiredSecrets $secrets,
    ) {}

    /**
     * @return string|null why the deployment can't go on; null when nothing is missing
     */
    public function handle(Deployment $deployment): ?string
    {
        return $this->secrets->message($deployment, $this->secrets->afterBuild($deployment));
    }
}
