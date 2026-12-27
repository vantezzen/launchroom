<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\ProtocolDocument;
use App\Enums\Transfers\TransferStatus;
use App\Enums\Transfers\TransferStreamState;
use App\Models\Transfers\DataTransfer;
use Spatie\LaravelData\Data;

/**
 * GET /daemon/v1/transfers/{id}/stream (protocol/schema/v1/transfer-stream.json,
 * D170). The totals are there once the source's task succeeded: the end of
 * the data is never guessed.
 */
final class TransferStream extends Data implements ProtocolDocument
{
    public function __construct(
        public TransferStreamState $state,
        public int $next,
        public int $acked,
        public ?int $chunks = null,
        public ?int $sizeBytes = null,
        public ?string $sha256 = null,
    ) {}

    public static function of(DataTransfer $transfer): self
    {
        return match ($transfer->status) {
            TransferStatus::Receiving => new self(TransferStreamState::Open, $transfer->next_chunk, $transfer->acked_chunk),
            TransferStatus::Ready => new self(TransferStreamState::Complete, $transfer->next_chunk, $transfer->acked_chunk, $transfer->chunk_count, $transfer->size_bytes, $transfer->digest),
            TransferStatus::Failed, TransferStatus::Expired => new self(TransferStreamState::Failed, $transfer->next_chunk, $transfer->acked_chunk),
        };
    }

    public function toProtocol(): array
    {
        return [
            'apiVersion' => self::API_VERSION,
            'kind' => 'TransferStream',
            'state' => $this->state->value,
            'next' => $this->next,
            'acked' => $this->acked,
            ...array_filter(['chunks' => $this->chunks, 'sizeBytes' => $this->sizeBytes, 'sha256' => $this->sha256], static fn (int|string|null $value): bool => $value !== null),
        ];
    }
}
