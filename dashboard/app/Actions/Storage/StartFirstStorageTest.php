<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Exceptions\DomainRuleViolation;
use App\Models\Storage\Storage;

/**
 * The speed test after a storage was set up (D170). Its server has to use
 * the storage first, so it starts when a report says it does. What is in
 * the way now (offline, data moving) isn't tomorrow: the next report tries again.
 */
final readonly class StartFirstStorageTest
{
    public function __construct(
        private TestStorage $test,
    ) {}

    public function handle(int $storageId): void
    {
        $storage = Storage::query()->whereKey($storageId)->firstTestDue()->first();

        if (! $storage instanceof Storage) {
            return;
        }

        try {
            $this->test->handle($storage);
        } catch (DomainRuleViolation) {
            // Asked again with the next report.
        }
    }
}
