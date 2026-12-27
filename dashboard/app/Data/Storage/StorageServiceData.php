<?php

declare(strict_types=1);

namespace App\Data\Storage;

use Spatie\LaravelData\Data;

/** A service whose data is on a storage or a server's built-in disk (D170). */
final class StorageServiceData extends Data
{
    public function __construct(
        /** The service instance: what "Move to another storage" acts on. */
        public string $instanceId,
        public string $name,
        /** "Shop / production". */
        public string $detail,
        /** Glyph key (App\Support\Canvas\ServiceGlyph), as on the canvas. */
        public string $logo,
        /** Null while its server hasn't measured it. */
        public ?int $bytes,
        public string $href,
        public string $server,
    ) {}
}
