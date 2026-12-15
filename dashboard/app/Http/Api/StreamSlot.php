<?php

declare(strict_types=1);

namespace App\Http\Api;

use Closure;

/**
 * One open stream's place in StreamSlots. Released once, whichever comes
 * first: the stream ending or the request shutting down.
 */
final class StreamSlot
{
    private bool $released = false;

    /**
     * @param  Closure(): void  $release
     */
    public function __construct(private readonly Closure $release) {}

    public function release(): void
    {
        if ($this->released) {
            return;
        }

        $this->released = true;
        ($this->release)();
    }
}
