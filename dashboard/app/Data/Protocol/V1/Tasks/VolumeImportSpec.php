<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;

/**
 * Inspects a volume or extracts an archive into it (protocol
 * VolumeImportSpec, D55), or copies another platform's volume on the same
 * server into it (`foreignVolume`, D142), or reads what another server
 * sends at the same time (`stream`, D170).
 */
final class VolumeImportSpec extends TaskSpec
{
    /**
     * @param  'inspect'|'import'  $mode
     */
    public function __construct(
        public string $mode,
        public string $volume,
        public ?TransferRef $file = null,
        public ?bool $replace = null,
        public ?int $stripComponents = null,
        public ?FileOwner $owner = null,
        public ?string $foreignVolume = null,
        public ?TransferStreamRef $stream = null,
    ) {}

    public function type(): DaemonTaskType
    {
        return DaemonTaskType::VolumeImport;
    }

    /** Older servers refuse a foreign volume and a stream (strict decoding). */
    public function requiredFeatures(): array
    {
        return [
            ...($this->foreignVolume === null ? [] : [DaemonFeature::ForeignVolumeCopy]),
            ...($this->stream instanceof TransferStreamRef ? [DaemonFeature::StreamTransfer] : []),
        ];
    }
}
