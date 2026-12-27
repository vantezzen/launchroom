<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Support\Servers\DiskSize;
use Spatie\LaravelData\Data;

/** The service whose data makes up most of a disk's growth (D172). */
final class DiskGrowerData extends Data
{
    public function __construct(
        /** The service instance. */
        public string $instanceId,
        public string $name,
        /** "Analytics / production". */
        public string $detail,
        public int $perDayMb,
        public string $href,
    ) {}

    /** "umami-db (Analytics / production) grows by about 18 GB a day." */
    public function sentence(): string
    {
        return "{$this->name} ({$this->detail}) grows by about ".DiskSize::text($this->perDayMb).' a day.';
    }
}
