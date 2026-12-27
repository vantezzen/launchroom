<?php

declare(strict_types=1);

namespace App\Actions\Transfers;

use App\Enums\DaemonTaskStatus;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Moves\AdvanceServerMovesJob;
use App\Models\Server;
use App\Models\Transfers\DataImportRun;
use App\Models\Transfers\DataTransfer;
use App\Services\Transfers\DaemonTransfers;
use App\Services\Transfers\TransferStore;
use App\Services\Transfers\TransferStreams;
use Illuminate\Support\Facades\DB;

/**
 * The target of a stream wrote every chunk below $next (D170, docs/14
 * §13.5): they are deleted. A higher $attempt than before can't continue
 * what the last one wrote, so the stream starts over if chunks are gone.
 */
final readonly class AcknowledgeStream
{
    public function __construct(
        private DaemonTransfers $transfers,
        private TransferStore $store,
        private TransferStreams $streams,
    ) {}

    /** @return bool false: the stream isn't this server's to read any more */
    public function handle(Server $server, DataTransfer $transfer, int $next, int $attempt): bool
    {
        $written = DB::transaction(function () use ($server, $transfer, $next, $attempt): ?array {
            $row = DataTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if (! $this->transfers->readable($server, $row->public_id) instanceof DataTransfer) {
                return null;
            }

            $current = DataImportRun::query()->where('transfer_id', $row->id)->latest('id')->with('daemonTask')->first()?->daemonTask;

            if ($current?->status !== DaemonTaskStatus::Leased || $current->attempt !== $attempt || $attempt < $row->target_attempt) {
                throw DomainRuleViolation::conflict('Another attempt reads this stream now.');
            }

            if ($attempt > $row->target_attempt) {
                if ($row->acked_chunk > 0) {
                    $this->streams->startOver($row);
                    dispatch(new AdvanceServerMovesJob);
                }

                $row->forceFill(['target_attempt' => $attempt])->save();
            }

            if ($next > $row->next_chunk) {
                throw DomainRuleViolation::conflict('This chunk hasn’t been sent yet.');
            }

            $from = $row->acked_chunk;
            $row->forceFill(['acked_chunk' => max($from, $next), 'last_used_at' => now()])->save();

            return [$from, $next];
        });

        if ($written === null) {
            return false;
        }

        $this->store->deleteChunks($transfer, $written[0], $written[1]);

        return true;
    }
}
