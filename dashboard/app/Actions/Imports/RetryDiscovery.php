<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\Imports\ImportRunStatus;
use App\Events\Broadcasts\ImportChanged;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Imports\DiscoverImportSourceJob;
use App\Models\Imports\ImportRun;
use Illuminate\Support\Facades\DB;

/**
 * Reads the source again after reading stopped (docs/25 §2.2), from the
 * checkpoint it reached.
 */
final readonly class RetryDiscovery
{
    public function handle(ImportRun $run): ImportRun
    {
        return DB::transaction(function () use ($run): ImportRun {
            $locked = ImportRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ImportRunStatus::Discovering) {
                throw DomainRuleViolation::conflict('This import has read its source already.');
            }

            if ($locked->error !== null) {
                $locked->forceFill(['error' => null, 'resume_at' => null, 'discovery' => [...$locked->discovery, 'failure' => null, 'missing' => []]])->save();
                ImportChanged::about($locked);
            }

            dispatch(new DiscoverImportSourceJob($locked->id));

            return $locked;
        });
    }
}
