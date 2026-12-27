<?php

declare(strict_types=1);

namespace App\Actions\LiveMoment;

use App\Models\Environment;
use App\Queries\LiveMoment;
use Illuminate\Support\Facades\DB;

/**
 * Closes "Site is live" on an environment's canvas (D166): every
 * deployment that went live there within the hour is marked, so a template
 * whose services went live together closes at once. For the whole team:
 * the moment belongs to the deploy, not to one person.
 */
final readonly class DismissLiveMoment
{
    public function __construct(private LiveMoment $moments) {}

    public function handle(Environment $environment): void
    {
        DB::transaction(function () use ($environment): void {
            $this->moments->dismissable($environment)->update(['live_moment_dismissed_at' => now()]);
        });
    }
}
