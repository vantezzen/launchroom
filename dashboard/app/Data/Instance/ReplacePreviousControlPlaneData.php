<?php

declare(strict_types=1);

namespace App\Data\Instance;

use App\Data\Storage\StorageStepInput;
use Spatie\LaravelData\Data;

/** POST recovery/replace: where the old server's data goes (D170). */
final class ReplacePreviousControlPlaneData extends Data
{
    /**
     * @param  array<string, string>  $places  by the volume's public id
     */
    public function __construct(
        public array $places = [],
        public bool $confirmed = false,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'places' => ['array', 'max:500'],
            'places.*' => ['string', 'max:40', 'regex:'.StorageStepInput::CHOICE],
        ];
    }
}
