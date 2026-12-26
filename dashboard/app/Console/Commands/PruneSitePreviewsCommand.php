<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\SitePreviews\PruneSitePreviews;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('launchroom:site-previews:prune')]
#[Description('Delete site previews of older deployments and orphaned preview files')]
final class PruneSitePreviewsCommand extends Command
{
    public function handle(PruneSitePreviews $prune): int
    {
        $this->components->info(sprintf('Pruned %d site previews.', $prune->handle()));

        return self::SUCCESS;
    }
}
