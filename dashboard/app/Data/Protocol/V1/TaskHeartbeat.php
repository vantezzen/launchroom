<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\ProtocolDocument;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * POST /daemon/v1/tasks/{id}/heartbeat (protocol/schema/v1/task-heartbeat.json).
 */
final class TaskHeartbeat extends Data
{
    public function __construct(
        #[In([ProtocolDocument::API_VERSION])]
        public string $apiVersion,
        #[In(['TaskHeartbeat'])]
        public string $kind,
        #[Min(1)]
        public int $attempt,
        #[Max(256)]
        public string|Optional $progress = new Optional,
        /** Running access tasks (docs/03 §12.1). */
        public AccessStatus|null|Optional $access = new Optional,
        /** Running volume_copy tasks (D170). */
        public CopyProgress|null|Optional $copy = new Optional,
    ) {}
}
