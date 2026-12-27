<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Models\Transfers\DataTransfer;
use Spatie\LaravelData\Data;

/** The stream a volume_import reads while another server's volume_export writes it (protocol TransferStreamRef, D170). */
final class TransferStreamRef extends Data
{
    public function __construct(
        public string $id,
        public int $chunkBytes,
        /** The data as last measured: the server refuses to start without room for it. */
        public int $expectBytes,
    ) {}

    public static function of(DataTransfer $transfer, int $expectBytes): self
    {
        return new self($transfer->public_id, $transfer->chunk_bytes, min(max(0, $expectBytes), config()->integer('launchroom.transfers.stream_max_bytes')));
    }
}
