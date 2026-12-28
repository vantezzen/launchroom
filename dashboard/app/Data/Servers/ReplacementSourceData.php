<?php

declare(strict_types=1);

namespace App\Data\Servers;

use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/**
 * What a service of a dead server goes back to, for the people deciding
 * about it: which state, and so what is lost.
 */
final class ReplacementSourceData extends Data
{
    public function __construct(
        /** Short id of the snapshot. */
        public string $snapshot,
        public bool $pointInTime,
        /** When the backup was taken, or the newest change archived. */
        public ?CarbonInterface $restoresTo,
        /** Point in time: nothing up to then is missing. Null: the archive had fallen behind. */
        public ?CarbonInterface $completeTo,
    ) {}

    public static function fromSource(ReplacementSource $source): self
    {
        return new self($source->shortId(), $source->pointInTime(), $source->restoresTo, $source->completeTo);
    }
}
