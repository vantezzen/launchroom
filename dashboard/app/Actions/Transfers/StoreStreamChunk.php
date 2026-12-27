<?php

declare(strict_types=1);

namespace App\Actions\Transfers;

use App\Data\Transfers\StreamChunkReceipt;
use App\Enums\Transfers\StreamChunkOutcome;
use App\Models\Server;
use App\Models\Transfers\DataTransfer;
use App\Services\Transfers\DaemonTransfers;
use App\Services\Transfers\TransferStore;
use App\Services\Transfers\TransferStreams;
use App\Support\Protocol\Grammar;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Takes chunk $index of a stream from the server that sends it (D170,
 * docs/14 §13.5). Chunks come in order and never change: a source that
 * starts again only proves that it still reads the same ($claimed is the
 * digest it read, without the bytes). At most `transfers.stream_window`
 * chunks wait for the target.
 */
final readonly class StoreStreamChunk
{
    public function __construct(
        private DaemonTransfers $transfers,
        private TransferStore $store,
    ) {}

    public function handle(Server $server, DataTransfer $transfer, int $index, #[SensitiveParameter] string $body, ?string $claimed = null): StreamChunkReceipt
    {
        return DB::transaction(function () use ($server, $transfer, $index, $body, $claimed): StreamChunkReceipt {
            $row = DataTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            // Again under the lock: the stream may have started over since.
            if (! $this->transfers->writable($server, $row->public_id) instanceof DataTransfer) {
                return new StreamChunkReceipt(StreamChunkOutcome::Ended);
            }

            $next = $row->next_chunk;

            if ($claimed !== null && ($body !== '' || preg_match(Grammar::HEX64, $claimed) !== 1)) {
                return new StreamChunkReceipt(StreamChunkOutcome::Refused, $next);
            }

            if ($index < $next) {
                $same = hash_equals(TransferStreams::digestOf($row, $index) ?? '', $claimed ?? hash('sha256', $body));

                return new StreamChunkReceipt($same ? StreamChunkOutcome::Stored : StreamChunkOutcome::Refused, $next);
            }

            if ($index > $next || $claimed !== null) {
                return new StreamChunkReceipt(StreamChunkOutcome::NotNext, $next);
            }

            $length = strlen($body);

            // Only the last chunk is shorter, so nothing may follow a short one.
            if ($length < 1 || $length > $row->chunk_bytes || $row->size_bytes !== $next * $row->chunk_bytes || $row->size_bytes + $length > config()->integer('launchroom.transfers.stream_max_bytes')) {
                return new StreamChunkReceipt(StreamChunkOutcome::Refused, $next);
            }

            if ($next - $row->acked_chunk >= config()->integer('launchroom.transfers.stream_window')) {
                return new StreamChunkReceipt(StreamChunkOutcome::Full, $next);
            }

            $this->store->put($row, $index, $body);
            DB::table('transfer_chunk_digests')->insert(['transfer_id' => $row->id, 'n' => $index, 'sha256' => hash('sha256', $body)]);
            $row->forceFill(['next_chunk' => $next + 1, 'size_bytes' => $row->size_bytes + $length, 'last_used_at' => now()])->save();

            return new StreamChunkReceipt(StreamChunkOutcome::Stored, $next + 1);
        });
    }
}
