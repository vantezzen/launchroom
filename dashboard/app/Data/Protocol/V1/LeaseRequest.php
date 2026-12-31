<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\ProtocolDocument;
use App\Enums\DaemonTaskType;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * POST /daemon/v1/tasks/lease (protocol/schema/v1/lease-request.json).
 */
final class LeaseRequest extends Data
{
    /**
     * @param  list<string>  $types
     */
    public function __construct(
        #[In([ProtocolDocument::API_VERSION])]
        public string $apiVersion,
        #[In(['LeaseRequest'])]
        public string $kind,
        #[Min(1), Max(16)]
        public int $max,
        #[Min(1)]
        public array $types,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        // The names as text: Laravel's enum rule spells out all cases each time it looks at the rule.
        return ['types.*' => ['string', 'in:'.implode(',', array_column(DaemonTaskType::cases(), 'value'))]];
    }

    /**
     * @return list<DaemonTaskType>
     */
    public function taskTypes(): array
    {
        return array_values(array_unique(array_map(DaemonTaskType::from(...), $this->types), SORT_REGULAR));
    }
}
