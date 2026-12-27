<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Support\PublicId;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/** GET services/{serviceInstance}/storage-plan (D170): the plan for some of its data; null is all of it. */
final class ServiceStoragePlanQuery extends Data
{
    /**
     * @param  list<string>|null  $volumes
     */
    public function __construct(
        #[Max(64)]
        public ?array $volumes = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return ['volumes.*' => ['string', 'distinct', 'regex:'.PublicId::regex('vol')]];
    }
}
