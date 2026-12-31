<?php

declare(strict_types=1);

namespace App\Console\Commands\Backups;

use App\Actions\Backups\AdoptStoredBackups;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Run by `install.sh --restore` once the restored dashboard is up.
 */
#[Signature('launchroom:backups:adopt')]
#[Description('After a restore: record the database and volume backups made after launchroom\'s own')]
final class AdoptStoredBackupsCommand extends Command
{
    public function handle(AdoptStoredBackups $adopt): int
    {
        ['found' => $found, 'failed' => $failed] = $adopt->handle();
        $this->line($found === 1 ? 'Found 1 newer backup.' : "Found {$found} newer backups.");

        foreach ($failed as $storage => $error) {
            $this->components->error("Could not read {$storage}: {$error}");
        }

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
