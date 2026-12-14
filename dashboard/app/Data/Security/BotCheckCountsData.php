<?php

declare(strict_types=1);

namespace App\Data\Security;

use App\Support\Metrics\Cast;
use Spatie\LaravelData\Data;

/**
 * What the domains' bot protection did (D158), from the request metrics:
 * visitors shown the check page, checks solved, wrong or expired answers,
 * search engines let through after verification, and (Log only) visitors
 * that would have been checked. `domains`: how many domains have it on.
 */
final class BotCheckCountsData extends Data
{
    public function __construct(
        public int $challenged = 0,
        public int $passed = 0,
        public int $failed = 0,
        public int $crawler = 0,
        public int $detected = 0,
        public int $domains = 0,
    ) {}

    /** The SQL sums {@see self::fromRow()} reads. */
    public const string SUM_SQL = 'coalesce(sum(bot_challenged), 0) as bot_challenged, coalesce(sum(bot_passed), 0) as bot_passed, coalesce(sum(bot_failed), 0) as bot_failed, coalesce(sum(bot_crawler), 0) as bot_crawler, coalesce(sum(bot_detected), 0) as bot_detected';

    public static function fromRow(?object $row, int $domains): self
    {
        return new self(
            challenged: Cast::id($row->bot_challenged ?? null),
            passed: Cast::id($row->bot_passed ?? null),
            failed: Cast::id($row->bot_failed ?? null),
            crawler: Cast::id($row->bot_crawler ?? null),
            detected: Cast::id($row->bot_detected ?? null),
            domains: $domains,
        );
    }
}
