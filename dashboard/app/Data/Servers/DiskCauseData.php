<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Support\Servers\DiskSize;
use Spatie\LaravelData\Data;

/**
 * What takes the most space on a server's disk (D169): a service's volume,
 * the images, the build cache or backup data waiting to be sent.
 */
final class DiskCauseData extends Data
{
    public function __construct(
        /** "umami-db", "Images". */
        public string $label,
        /** "Analytics / production" for a service. */
        public ?string $detail,
        public int $sizeMb,
        /** The service, or where the server's own data is cleaned up. */
        public string $href,
        /** It belongs to a service that still runs from it. */
        public bool $service,
    ) {}

    /** "umami-db (Analytics / production) takes 180 GB." */
    public function sentence(): string
    {
        $who = $this->detail === null ? $this->label : "{$this->label} ({$this->detail})";

        return $who.($this->label === 'Images' ? ' take ' : ' takes ').DiskSize::text($this->sizeMb).'.';
    }
}
