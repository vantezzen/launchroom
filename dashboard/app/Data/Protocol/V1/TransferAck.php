<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\ProtocolDocument;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/** POST /daemon/v1/transfers/{id}/ack: the target has written every chunk below `next` (protocol/schema/v1/transfer-ack.json, D170). */
final class TransferAck extends Data
{
    public function __construct(
        #[In([ProtocolDocument::API_VERSION])]
        public string $apiVersion,
        #[In(['TransferAck'])]
        public string $kind,
        #[Min(0)]
        public int $next,
        /** The import task's attempt. */
        #[Min(1)]
        public int $attempt,
    ) {}
}
