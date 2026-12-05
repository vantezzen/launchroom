<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\Imports\ImportSourceKind;
use LogicException;
use SensitiveParameter;

/**
 * What a reader needs to talk to one source (docs/25 §2.2): the platform,
 * the panel's address for self-hosted sources, the token (revealed from
 * `import_sources.token` right before the call) and the owner-only
 * permission to reach a panel on a private address (R5). Never serialized
 * or printed.
 */
final readonly class SourceConnection
{
    public function __construct(
        public ImportSourceKind $kind,
        #[SensitiveParameter] public string $token,
        public ?string $baseUrl = null,
        /** The team or workspace at the source the token is limited to, when the platform has one. */
        public ?string $scope = null,
        public bool $allowPrivateNetwork = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['kind' => $this->kind, 'token' => '[redacted]', 'baseUrl' => $this->baseUrl, 'scope' => $this->scope, 'allowPrivateNetwork' => $this->allowPrivateNetwork];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('Source connections cannot be serialized.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Source connections cannot be unserialized.');
    }
}
