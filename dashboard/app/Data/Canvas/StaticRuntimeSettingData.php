<?php

declare(strict_types=1);

namespace App\Data\Canvas;

use App\Data\Protocol\V1\BuildSummary;
use App\Data\Protocol\V1\StaticOutput;
use App\Enums\Builds\StaticKept;
use Spatie\LaravelData\Data;

/**
 * Settings → Build's line about how a static site runs (D149): served by the
 * edge from the build's files, or why it keeps its container. `switchable`
 * shows the "Run as a container" switch (decision `edge-static` in
 * disabledDecisions); it is on when the build kept the container for it.
 */
final class StaticRuntimeSettingData extends Data
{
    public const string DECISION = 'edge-static';

    public function __construct(
        public bool $servedByEdge,
        public string $line,
        public bool $switchable,
    ) {}

    /**
     * From the latest build's summary; a start command of the service keeps
     * the container whatever the build said (StaticRuntime). Null when the
     * build isn't a static site.
     *
     * @param  list<string>|null  $startCommand  the service's own start command
     */
    public static function of(?BuildSummary $summary, ?array $startCommand): ?self
    {
        if ($summary?->static instanceof StaticOutput) {
            return $startCommand !== null
                ? new self(false, StaticKept::StartCommand->sentence(), false)
                : new self(true, 'Served by the edge from the build’s files. It uses no memory and has nothing to wake.', true);
        }

        $kept = $summary?->staticKept;

        return $kept instanceof StaticKept ? new self(false, $kept->sentence(), $kept === StaticKept::TurnedOff) : null;
    }
}
