<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\MissingScope;
use App\Data\Imports\SourceInventory;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\SourceFailureReason;
use App\Events\Broadcasts\ImportChanged;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Jobs\Imports\DiscoverImportSourceJob;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\Team;
use App\Services\Git\ConnectedRepositoryLookup;
use App\Services\Git\GitProviders;
use App\Services\Imports\ImportPlans;
use App\Services\Imports\ImportVault;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Services\Imports\RunDiscoveryProgress;
use App\Services\Imports\TeamRepositoryFiles;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads a run's source into its sealed inventory and vault (docs/25 §2.2),
 * from the checkpoint when an earlier read paused. Complete: the first
 * plan is computed with the default choices and the run moves to
 * planning. A rate limit stores the checkpoint and continues at the
 * source's time. A failure stops with the reader's sentence (a revoked
 * token asks for a new one); nothing read so far is lost.
 */
final readonly class DiscoverImportSource
{
    private const int LOCK_SECONDS = 1900;

    public function __construct(
        private SourceReaderRegistry $readers,
        private ImportVault $vault,
        private ImportPlans $plans,
        private ConnectedRepositoryLookup $repositories,
        private GitProviders $providers,
    ) {}

    public function handle(int $runId): void
    {
        $lock = Cache::lock('imports:discover:'.$runId, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return;
        }

        try {
            $this->discover($runId);
        } finally {
            $lock->release();
        }
    }

    private function discover(int $runId): void
    {
        $run = ImportRun::query()->with('source')->find($runId);

        if (! $run instanceof ImportRun || $run->status !== ImportRunStatus::Discovering || $run->error !== null || $run->resume_at?->isFuture() === true) {
            return;
        }

        $source = $run->source;

        if (! $source instanceof ImportSource || ! $source->hasToken()) {
            $this->fail($run, SourceFailureReason::Unauthorized, "The connection to {$run->source_label} was removed. Connect it again to read it.");

            return;
        }

        if (! $this->readers->supports($source->kind)) {
            $this->fail($run, SourceFailureReason::UnexpectedResponse, "Imports from {$source->kind->label()} aren’t available in this release.");

            return;
        }

        $values = $this->vault->values($run);

        try {
            $result = $this->readers->for($source->kind)->discover(
                // Hosted readers read config files (vercel.json, netlify.toml) through the team's git connections.
                $this->vault->connection($source)->withFiles(new TeamRepositoryFiles($this->repositories, $this->providers, Team::query()->findOrFail($run->team_id))),
                $values,
                new RunDiscoveryProgress($run),
                $this->vault->checkpoint($run),
            );
        } catch (SourceReaderFailed $e) {
            if ($e->reason === SourceFailureReason::RateLimited && $e->retryAt instanceof CarbonImmutable) {
                $this->pause($run, $values, null, $e->retryAt);

                return;
            }

            $this->fail($run, $e->reason, $e->getMessage(), $e->missing);
            $source->forceFill(['last_error' => mb_strcut($e->getMessage(), 0, 1024)])->save();

            return;
        } catch (Throwable $e) {
            // Never the exception's message: it may quote a response.
            Log::warning('Reading an import source failed', ['run' => $run->public_id, 'kind' => $source->kind->value, 'error' => $e::class]);
            report($e);
            $this->fail($run, SourceFailureReason::UnexpectedResponse, "Reading {$source->kind->label()} stopped unexpectedly. Try again.");

            return;
        }

        if ($result->isComplete()) {
            $this->complete($run, $source, $values, $result);

            return;
        }

        $this->pause($run, $values, $result, $result->resumeAt ?? CarbonImmutable::now()->addMinute());
    }

    private function complete(ImportRun $run, ImportSource $source, SealedValues $values, DiscoveryResult $result): void
    {
        $inventory = $result->inventory;

        if (! $inventory instanceof SourceInventory) {
            return;
        }

        DB::transaction(function () use ($run, $source, $values, $inventory): void {
            $locked = ImportRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ImportRunStatus::Discovering) {
                return;
            }

            $this->vault->storeInventory($locked, $inventory);
            $this->vault->storeValues($locked, $values);
            $this->vault->storeCheckpoint($locked, null);
            $locked->setRelation('source', $source);
            $locked->plan = $this->plans->plan($locked, $locked->choices, $values)->plan;
            $locked->resume_at = null;
            $locked->discovery = [...$locked->discovery, 'failure' => null, 'missing' => []];
            $locked->transitionTo(ImportRunStatus::Planning);
            $source->forceFill(['verified_at' => now(), 'last_error' => null])->save();
            ImportChanged::about($locked);
        });
    }

    private function pause(ImportRun $run, SealedValues $values, ?DiscoveryResult $result, CarbonImmutable $resumeAt): void
    {
        DB::transaction(function () use ($run, $values, $result, $resumeAt): void {
            $locked = ImportRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ImportRunStatus::Discovering) {
                return;
            }

            $this->vault->storeValues($locked, $values);

            if ($result?->checkpoint instanceof DiscoveryCheckpoint) {
                $this->vault->storeCheckpoint($locked, $result->checkpoint);
                $locked->discovery = [...$locked->discovery, 'done' => $result->checkpoint->done, 'total' => $result->checkpoint->total];
            }

            $locked->resume_at = $resumeAt;
            $locked->save();
            ImportChanged::about($locked);
        });

        dispatch(new DiscoverImportSourceJob($run->id))->delay($resumeAt);
    }

    /**
     * @param  list<MissingScope>  $missing
     */
    private function fail(ImportRun $run, SourceFailureReason $reason, string $message, array $missing = []): void
    {
        $run->forceFill([
            'error' => mb_strcut($message, 0, 2048),
            'resume_at' => null,
            'discovery' => [...$run->discovery, 'failure' => $reason->value, 'missing' => array_map(static fn (MissingScope $scope): array => $scope->toArray(), $missing)],
        ])->save();
        ImportChanged::about($run);
    }
}
