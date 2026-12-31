<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Support\Protocol\Limits;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

final class LogLine extends Data
{
    public function __construct(
        #[Regex(Report::TIME_PATTERN)]
        public string $time,
        #[In(['stdout', 'stderr', 'system'])]
        public string $stream,
        /**
         * May be empty: programs print blank lines, and `required` would refuse
         * the whole batch for one of them. Attributes, not rules(): with
         * rules(), Laravel unpacks the whole batch again for each line.
         */
        #[Present, StringType, Max(Limits::LOG_LINE_BYTES)]
        public string $text,
        /** Build/release step the line belongs to (`clone`, `install`, `run`, …). */
        #[Max(128)]
        public string|Optional $step = new Optional,
    ) {}
}
