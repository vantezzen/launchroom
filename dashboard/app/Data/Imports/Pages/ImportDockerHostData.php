<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * One of the team's servers on the "A Docker host" form (D143, docs/25
 * §2.6): whether its own switch allows reading it, until when, and the
 * command that allows it when it doesn't.
 */
final class ImportDockerHostData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public bool $online,
        /** ISO 8601; null: reading isn't allowed on the server. */
        public ?string $allowedUntil,
        /** The command to run on the server (the control-plane server has the `launchroom` helper). */
        public string $command,
        public bool $controlPlane,
    ) {}
}
