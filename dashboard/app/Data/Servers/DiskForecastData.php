<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Support\Servers\DiskSize;
use Spatie\LaravelData\Data;

/** When a server's disk will be full if it keeps filling up like it does (App\Support\Servers\DiskForecast). */
final class DiskForecastData extends Data
{
    public function __construct(
        public int $perDayMb,
        public int $freeMb,
        public float $daysLeft,
    ) {}

    /** "in less than a day", "in about 3 days". */
    public function when(): string
    {
        $days = (int) round($this->daysLeft);

        return match (true) {
            $this->daysLeft < 1 => 'in less than a day',
            $days === 1 => 'in about a day',
            default => "in about {$days} days",
        };
    }

    /** @param  string  $disk  what "It" is, when the sentence before is about something else */
    public function sentence(string $disk = 'It'): string
    {
        return $disk.' grew by about '.DiskSize::text($this->perDayMb).' a day recently and has '.DiskSize::text($this->freeMb).' left.';
    }
}
