<?php

declare(strict_types=1);

namespace App\Console\Commands\Transfers;

use App\Actions\Buckets\AdvanceBucketBackings;
use App\Actions\Databases\AdvanceDatabasePasswords;
use App\Actions\Databases\AdvanceDatabaseUpgrades;
use App\Actions\Transfers\AdvanceCopies;
use App\Actions\Transfers\AdvanceImports;
use App\Actions\Transfers\SweepDatabasePreparations;
use App\Actions\Transfers\SyncTransferTasks;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('launchroom:transfers:tick')]
#[Description('Move data imports, copies, database upgrades and bucket moves forward and mirror import/export task outcomes (docs/14 §12.5, §15)')]
final class TransfersTickCommand extends Command
{
    public function handle(SyncTransferTasks $sync, AdvanceImports $advance, AdvanceCopies $copies, SweepDatabasePreparations $preparations, AdvanceDatabaseUpgrades $upgrades, AdvanceDatabasePasswords $passwords, AdvanceBucketBackings $backings): int
    {
        $sync->handle();
        $advance->handle();
        $copies->handle();
        $preparations->handle();
        // Major database upgrades (D148, docs/14 §15).
        $upgrades->handle();
        // Password changes of databases (D180, docs/14 §20).
        $passwords->handle();
        // Bucket service files moving to or from a provider (D150, docs/14 §16).
        $backings->handle();

        return self::SUCCESS;
    }
}
