<?php

declare(strict_types=1);

namespace App\Data\Servers;

/**
 * Outcome of the signed check after "Switch now" (App\Services\Http\IngressSwitchProbe).
 */
final readonly class IngressSwitchProbeData
{
    private function __construct(
        public bool $ok,
        /** Why it didn't pass, in product words. */
        public ?string $error,
    ) {}

    public static function passed(): self
    {
        return new self(true, null);
    }

    public static function failed(string $error): self
    {
        return new self(false, $error);
    }
}
