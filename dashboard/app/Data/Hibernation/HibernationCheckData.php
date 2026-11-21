<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use Spatie\LaravelData\Data;

/**
 * One row of Settings → Hibernation's checks (docs/24 §13.1): the domain,
 * the server and the private network. `ok` null: can't be told yet (not
 * running on a server).
 */
final class HibernationCheckData extends Data
{
    public function __construct(
        /** domain, server or network */
        public string $kind,
        public ?bool $ok,
        public string $text,
        public ?HibernationReasonData $reason = null,
    ) {}
}
