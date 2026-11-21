<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Data;

/**
 * NodeState `hibernation.groups[]` (docs/24 §4.1): services that hibernate
 * and wake together. `key` is the environment (a preview, `env_…`) or the
 * service instance (`sin_…`, exactly one member).
 */
final class HibernationGroupSpec extends Data
{
    /**
     * @param  list<array{service: string, stage: int}>  $members
     */
    public function __construct(
        public string $key,
        public string $environment,
        public array $members,
        public int $idleMinutes,
        public bool $wakeScreen = false,
    ) {}

    /**
     * Go Duration text: "30m", "1h", "24h".
     */
    public function idleAfter(): string
    {
        return $this->idleMinutes % 60 === 0 ? intdiv($this->idleMinutes, 60).'h' : "{$this->idleMinutes}m";
    }

    /**
     * @return array<string, mixed>
     */
    public function toProtocol(): array
    {
        return [
            'key' => $this->key,
            'environment' => $this->environment,
            'members' => $this->members,
            'idleAfter' => $this->idleAfter(),
            ...($this->wakeScreen ? ['wakeScreen' => true] : []),
        ];
    }
}
