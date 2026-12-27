<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Models\Transfers\DataTransfer;
use Spatie\LaravelData\Data;

/**
 * The download transfer an export writes into (protocol TransferTarget).
 */
final class TransferTarget extends Data
{
    public function __construct(
        public string $id,
        public int $chunkBytes,
        /** Chunks go to another server in order while it reads them (feature streamTransfer, D170). */
        public ?bool $stream = null,
    ) {}

    public static function of(DataTransfer $transfer): self
    {
        return new self($transfer->public_id, $transfer->chunk_bytes, $transfer->isStream() ?: null);
    }
}
