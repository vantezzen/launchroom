<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Data\Protocol\V1\StorageSpec;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageSetupAction;

/**
 * Prepares a disk or network share for service data (protocol
 * StorageSetupSpec, D170). `disk` only with format, `expect` only with
 * adopt, take_over and fork. Pinned: its creator checks the server's `storage` feature.
 */
final class StorageSetupSpec extends TaskSpec
{
    public function __construct(
        public StorageSpec $storage,
        public StorageSetupAction $action,
        public ?StorageDevice $disk = null,
        public ?StorageMarkerRef $expect = null,
    ) {}

    public function requiredFeatures(): array
    {
        return [
            ...($this->storage->kind === StorageKind::Nfs ? [DaemonFeature::NetworkStorage] : []),
            ...(in_array($this->action, [StorageSetupAction::TakeOver, StorageSetupAction::Fork], true) || $this->expect?->server !== null ? [DaemonFeature::StorageClaims] : []),
        ];
    }

    public function type(): DaemonTaskType
    {
        return DaemonTaskType::StorageSetup;
    }
}
