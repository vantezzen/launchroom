<?php

declare(strict_types=1);

namespace App\Data\Moves;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** What moving a disk or a service without copying needs, before it starts (D170, docs/14 §13.8). */
#[TypeScript]
final class HandoverPlanData extends Data
{
    /**
     * @param  list<HandoverServiceData>  $services
     * @param  list<HandoverTargetData>  $targets
     * @param  list<string>  $blockers
     */
    public function __construct(
        /** The disk, or the storage a service's data is on. */
        public string $storage,
        public string $from,
        /** The picked server. */
        public ?string $target,
        public array $targets,
        public array $services,
        public array $blockers,
        public bool $canBackUpFirst,
        /** The server that has it isn't online, so a person has to say that it is off. */
        public bool $asksOff,
        /** That server still sees the disk, or it can't be said. */
        public ?string $offWarning,
    ) {}
}
