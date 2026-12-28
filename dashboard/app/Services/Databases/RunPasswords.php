<?php

declare(strict_types=1);

namespace App\Services\Databases;

use SensitiveParameter;

/**
 * The two passwords of an open password change (D180), decrypted.
 */
final readonly class RunPasswords
{
    public function __construct(
        /** The one that is valid afterwards. */
        #[SensitiveParameter] public string $target,
        #[SensitiveParameter] public string $other,
    ) {}

    public function turned(): self
    {
        return new self($this->other, $this->target);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['target' => '[redacted]', 'other' => '[redacted]'];
    }
}
