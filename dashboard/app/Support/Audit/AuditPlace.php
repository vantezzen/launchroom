<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * The names an audited change is told with; null when neither the entry nor
 * the database knows one any more.
 */
final readonly class AuditPlace
{
    public function __construct(
        public ?string $project,
        public ?string $environment,
        public ?string $service,
    ) {}
}
