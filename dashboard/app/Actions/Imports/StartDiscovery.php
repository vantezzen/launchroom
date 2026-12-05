<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\Imports\ImportRunStatus;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Imports\DiscoverImportSourceJob;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\User;
use App\Services\Imports\ImportRuns;
use Illuminate\Support\Facades\DB;

/**
 * Starts another import from a source the team kept connected (docs/25
 * §2): a new run reads it again. One open run per source.
 */
final readonly class StartDiscovery
{
    public function __construct(
        private ImportRuns $runs,
    ) {}

    public function handle(ImportSource $source, User $user): ImportRun
    {
        return DB::transaction(function () use ($source, $user): ImportRun {
            $source = ImportSource::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();

            if (! $source->hasToken()) {
                throw DomainRuleViolation::on('source', "{$source->label} isn’t connected anymore. Connect it again with a new token.");
            }

            $open = ImportRun::query()
                ->where('import_source_id', $source->id)
                ->whereIn('status', array_map(static fn (ImportRunStatus $status): string => $status->value, [ImportRunStatus::Discovering, ImportRunStatus::Planning]))
                ->latest('id')
                ->first();

            if ($open instanceof ImportRun) {
                return $open;
            }

            $run = $this->runs->open($source, $user);
            dispatch(new DiscoverImportSourceJob($run->id));

            return $run;
        });
    }
}
