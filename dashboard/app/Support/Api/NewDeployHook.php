<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Models\DeployHook;
use LogicException;
use SensitiveParameter;

/**
 * A deploy hook just created and its URL with the secret, which exists only
 * here. Refuses serialization; redacted in dumps.
 */
final readonly class NewDeployHook
{
    public function __construct(
        public DeployHook $hook,
        #[SensitiveParameter]
        public string $url,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['hook' => $this->hook->public_id, 'url' => '[redacted]'];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('New deploy hooks cannot be serialized.');
    }
}
