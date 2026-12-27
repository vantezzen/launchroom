<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Support\PublicId;
use Closure;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * POST services/{serviceInstance}/storage-move (D170). `storage` is a
 * storage's id or "own". `volumes`: which of the service's data moves; null
 * is all of it.
 */
final class StartStorageMoveInput extends Data
{
    /**
     * @param  list<string>|null  $volumes
     */
    public function __construct(
        public string $storage,
        #[Max(64)]
        public ?array $volumes = null,
        /** Seen and accepted: a plan that needs a confirmation. */
        public bool $confirmed = false,
    ) {}

    /**
     * @return array<string, list<string|Closure>>
     */
    public static function rules(): array
    {
        return [
            'storage' => ['required', 'string', static function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== StoragePlaceData::OWN && (! is_string($value) || preg_match(PublicId::regex('sto'), $value) !== 1)) {
                    $fail('Pick a storage of the server.');
                }
            }],
            'volumes.*' => ['string', 'distinct', 'regex:'.PublicId::regex('vol')],
        ];
    }
}
