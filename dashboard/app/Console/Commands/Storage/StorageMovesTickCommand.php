<?php

declare(strict_types=1);

namespace App\Console\Commands\Storage;

use App\Actions\Storage\AdvanceStorageAddressChanges;
use App\Actions\Storage\AdvanceStorageMoves;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('launchroom:storage-moves:tick')]
#[Description('Continue moves of service data between storages and changes of a storage’s address, and drop usage samples older than a week (D170)')]
final class StorageMovesTickCommand extends Command
{
    public function handle(AdvanceStorageMoves $advance, AdvanceStorageAddressChanges $addresses): int
    {
        $addresses->handle();
        $advance->handle();
        DB::table('storage_usage_samples')->where('at', '<', now()->subWeek())->delete();

        return self::SUCCESS;
    }
}
