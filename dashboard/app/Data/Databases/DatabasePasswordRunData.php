<?php

declare(strict_types=1);

namespace App\Data\Databases;

use App\Enums\Databases\DatabasePasswordStatus;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/**
 * A password change of a managed database (D180).
 */
final class DatabasePasswordRunData extends Data
{
    /**
     * @param  list<PasswordServiceData>  $services
     */
    public function __construct(
        public string $id,
        public DatabasePasswordStatus $status,
        /** On the way back to the old password. */
        public bool $restoring,
        public array $services,
        public ?string $error,
        public ?string $actorName,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $finishedAt,
        public bool $canPutBack,
    ) {}
}
