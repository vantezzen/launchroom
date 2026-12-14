<?php

declare(strict_types=1);

namespace App\Enums\Traces;

/**
 * What the edge's bot protection did with a traced request (D158, docs/23
 * tag 0x13): the outcome byte of the trace's `bot` field.
 */
enum TraceBot: string
{
    /** Shown the check page; the app didn't see the request. */
    case Challenged = 'challenged';
    /** Solved the check now and got a pass. */
    case Passed = 'passed';
    /** Sent a wrong or expired answer. */
    case Failed = 'failed';
    /** A search engine verified by its user agent and address ranges. */
    case Crawler = 'crawler';
    /** Log only: would have been shown the check page. */
    case Detected = 'detected';
    /** Carried a valid pass, served normally. */
    case Pass = 'pass';

    public static function fromByte(int $value): ?self
    {
        return match ($value) {
            1 => self::Challenged,
            2 => self::Passed,
            3 => self::Failed,
            4 => self::Crawler,
            5 => self::Detected,
            6 => self::Pass,
            default => null,
        };
    }
}
