<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Data\Storage\StorageStepInput;
use Spatie\LaravelData\Data;

/** POST servers/{server}/replace/left-out: bring back what a replacement left out (D170). */
final class RestoreLeftOutData extends Data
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
