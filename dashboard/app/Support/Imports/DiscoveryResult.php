<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\SourceInventory;
use Carbon\CarbonImmutable;

/**
 * What one discover() call ended with: the whole inventory, or a pause
 * (a rate limit) with the checkpoint to continue from and when.
 */
final readonly class DiscoveryResult
{
    private function __construct(
        public ?SourceInventory $inventory,
        public ?DiscoveryCheckpoint $checkpoint,
        public ?CarbonImmutable $resumeAt,
    ) {}

    public static function complete(SourceInventory $inventory): self
    {
        return new self($inventory, null, null);
    }

    public static function paused(DiscoveryCheckpoint $checkpoint, CarbonImmutable $resumeAt): self
    {
        return new self(null, $checkpoint, $resumeAt);
    }

    public function isComplete(): bool
    {
        return $this->inventory instanceof SourceInventory;
    }
}
