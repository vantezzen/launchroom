<?php

declare(strict_types=1);

namespace App\Data\External;

use App\Enums\External\ExternalCheckState;
use Spatie\LaravelData\Data;

/**
 * `service_instances.external_check` (D159): the last read-only check of
 * an external service's values in this environment, and where the values
 * point (a host name, never a value). Written on save and on "Check
 * again"; never on a timer.
 */
final class ExternalCheckData extends Data
{
    public function __construct(
        public ExternalCheckState $state,
        /** One sentence for people: "Postmark accepted the token." */
        public string $message,
        /** ISO 8601. */
        public string $checkedAt,
        /** Where the values point (smtp.example.com, db.example.com); null for providers and key/values. */
        public ?string $host = null,
    ) {}
}
