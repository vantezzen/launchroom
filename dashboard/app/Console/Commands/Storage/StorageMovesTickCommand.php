<?php

declare(strict_types=1);

namespace App\Console\Commands\Storage;

use App\Actions\Storage\AdvanceStorageAddressChanges;
use App\Actions\Storage\AdvanceStorageMoves;
use App\Queries\Storage\DiskGrowth;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('launchroom:storage-moves:tick')]
#[Description('Continue moves of service data between storages and changes of a storage’s address, and drop usage samples older than 30 days (D170, D172)')]
final class StorageMovesTickCommand extends Command
{
    public function handle(AdvanceStorageMoves $advance, AdvanceStorageAddressChanges $addresses): int
    {
        $addresses->handle();
        $advance->handle();

        foreach (['storage_usage_samples', 'volume_usage_samples'] as $table) {
            DB::table($table)->where('at', '<', now()->subDays(DiskGrowth::HISTORY_DAYS))->delete();
        }

        return self::SUCCESS;
    }
}
