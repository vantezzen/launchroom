<?php

declare(strict_types=1);

namespace App\Data\Canvas;

use App\Data\Instance\FirstAppStepData;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/**
 * A service's first deploy while it runs (U30, docs/08 §2): the steps
 * (Build, Start, Health check, Route) and the newest log line, drawn on its
 * canvas node so the wait shows progress instead of "Building" alone.
 */
final class FirstDeployData extends Data
{
    /**
     * @param  list<FirstAppStepData>  $steps
     */
    public function __construct(
        public string $deploymentId,
        public array $steps,
        public ?CarbonInterface $startedAt = null,
        /** The newest line of the deployment's tasks, ANSI codes removed, at most 200 characters. */
        public ?string $lastLine = null,
    ) {}
}
