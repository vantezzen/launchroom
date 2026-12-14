<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Security\ProvisionBotCheckKeys;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Bot check keys (D158): a key for every team with bot protection, rotation
 * after 30 days, deletion 7 days after retirement.
 */
#[Signature('launchroom:bot-check:keys')]
#[Description('Create, rotate and delete the teams\' bot check keys (D158)')]
final class ProvisionBotCheckKeysCommand extends Command
{
    public function handle(ProvisionBotCheckKeys $provision): int
    {
        $changed = $provision->handle();
        $this->info(count($changed) === 0 ? 'Bot check keys are up to date.' : 'Changed bot check keys for '.count($changed).' '.(count($changed) === 1 ? 'team' : 'teams').'.');

        return self::SUCCESS;
    }
}
