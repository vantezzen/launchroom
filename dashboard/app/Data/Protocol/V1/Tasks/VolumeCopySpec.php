<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Enums\DaemonTaskType;
use App\Enums\Storage\VolumeCopyPass;

/**
 * Copies a volume to another storage of the same server (protocol
 * VolumeCopySpec, D170). The server refuses it unless its state has the
 * volume at `source` and nothing at `target`. Pinned: its creator checks the
 * server's `storage` feature.
 */
final class VolumeCopySpec extends TaskSpec
{
    public function __construct(
        public string $volume,
        public string $service,
        public string $environment,
        public VolumeLocation $source,
        public VolumeLocation $target,
        public VolumeCopyPass $pass,
    ) {}

    public function type(): DaemonTaskType
    {
        return DaemonTaskType::VolumeCopy;
    }
}
