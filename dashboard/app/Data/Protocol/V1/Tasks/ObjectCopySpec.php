<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;

/**
 * Lists, copies or scans objects (protocol ObjectCopySpec, D144):
 * `inspect` lists the source (count, size, largest, a few keys) and, with a
 * target, counts what is there already; `copy` streams every object the
 * target doesn't hold with the same size and ETag yet (so a second run
 * continues); `scan` counts the values of the imported database's text
 * columns that start with old URL prefixes. launchroomd dials the source
 * with the remote-file address rules and the target only at its
 * container's own address. Pinned to the target's server; creators check
 * the `objectCopy` feature with a message. A workload source or an s3
 * target (moving a Bucket service to or from its provider, D150) also needs
 * `objectCopyBackings`.
 */
final class ObjectCopySpec extends TaskSpec
{
    /**
     * @param  'inspect'|'copy'|'scan'  $mode
     */
    public function __construct(
        public string $mode,
        public ?ObjectSource $source = null,
        public ?ObjectTarget $target = null,
        public ?UrlScanSpec $scan = null,
        public ?int $maxBytes = null,
        public ?int $maxObjects = null,
    ) {}

    public function type(): DaemonTaskType
    {
        return DaemonTaskType::ObjectCopy;
    }

    public function requiredFeatures(): array
    {
        return $this->source?->kind === 'workload' || $this->target?->isS3() === true
            ? [DaemonFeature::ObjectCopy, DaemonFeature::ObjectCopyBackings]
            : [DaemonFeature::ObjectCopy];
    }
}
