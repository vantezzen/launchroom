<?php

declare(strict_types=1);

namespace App\Services\Transfers;

use App\Data\Storage\DataSize;
use App\Enums\Storage\StoragePlanPurpose;
use App\Models\Backups\BackupRun;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Services\Storage\DataSizes;
use App\Services\Storage\IncomingData;

/** Whether a copy from another environment fits where the target keeps its data (D170). */
final readonly class CopySpace
{
    public function __construct(
        private IncomingData $incoming,
    ) {}

    /**
     * @param  Volume|null  $from  null: the source database's own
     * @param  Volume|null  $to  null: the target database's own
     * @param  BackupRun|null  $backup  null copies the live data
     */
    public function refusal(ServiceInstance $source, ServiceInstance $target, ?Volume $from, ?Volume $to, ?BackupRun $backup): ?string
    {
        $source->loadMissing('volumes');
        $target->loadMissing('volumes');
        $from ??= $source->volumes->sortBy('id')->first();
        $to ??= $target->volumes->sortBy('id')->first();

        if (! $to instanceof Volume) {
            return null;
        }

        $size = match (true) {
            $backup instanceof BackupRun => DataSizes::backup($backup),
            $from instanceof Volume => DataSizes::live($source, [$from])[$from->public_id],
            default => new DataSize,
        };

        return $this->incoming->refusal($target, $to, $size, StoragePlanPurpose::EnvironmentCopy, replaces: true);
    }
}
