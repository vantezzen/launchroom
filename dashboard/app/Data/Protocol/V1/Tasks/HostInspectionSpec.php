<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Regex;

/**
 * Reads the containers, volumes and networks another platform runs on a
 * server, for an import (protocol HostInspectionSpec, D143, docs/03
 * §13.6). Pinned to that server, one attempt. Values come back sealed to
 * `sealTo`, a key pair made for this task whose private half stays in the
 * import run's vault.
 */
final class HostInspectionSpec extends TaskSpec
{
    public function __construct(
        /** `x25519:<base64>` */
        #[Regex(Grammar::X25519_KEY)]
        public string $sealTo,
    ) {}

    public function type(): DaemonTaskType
    {
        return DaemonTaskType::HostInspection;
    }

    public function requiredFeatures(): array
    {
        return [DaemonFeature::HostInspection];
    }
}
