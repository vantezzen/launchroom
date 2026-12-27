<?php

declare(strict_types=1);

namespace App\Data\Storage;

use Spatie\LaravelData\Data;

/** POST …/storage-step (D170): the wizard's choices so far. Changes nothing. */
final class StorageStepInput extends Data
{
    /** `own`, a storage's public id, `later` for "Leave out for now", or `bring` for "Bring the disk along". */
    public const string CHOICE = '/^(own|later|bring|sto_[0-9A-HJKMNP-TV-Z]{26})$/';

    /**
     * @param  array<string, string>  $places  by the volume's public id
     * @param  list<string>|null  $restore  services restored from a backup; null is every one that has a backup
     */
    public function __construct(
        /** The server that takes over, where the wizard picks it. */
        public ?string $target = null,
        public array $places = [],
        public ?array $restore = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'target' => ['nullable', 'string', 'max:40'],
            'places' => ['array', 'max:500'],
            'places.*' => ['string', 'regex:'.self::CHOICE],
            'restore' => ['nullable', 'array', 'max:500'],
            'restore.*' => ['string', 'max:40'],
        ];
    }
}
