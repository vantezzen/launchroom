<?php

declare(strict_types=1);

namespace App\Data\Storage;

use Spatie\LaravelData\Data;

/** A service in the Storage step: its data in one old place (D170). */
final class StorageStepServiceData extends Data
{
    /**
     * @param  list<string>  $volumes  public ids a choice for it applies to
     */
    public function __construct(
        public string $id,
        public string $name,
        /** Glyph key (App\Support\Canvas\ServiceGlyph), as on the canvas. */
        public string $logo,
        public array $volumes,
        /** What arrives on the new server; null when nothing says. */
        public ?int $bytes,
        /** Without a backup: it starts empty. */
        public bool $empty,
        /** `own`, a storage, `later`, or null when nothing has room. */
        public ?string $place,
        public ?string $refusal,
    ) {}
}
