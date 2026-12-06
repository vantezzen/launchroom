<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\Wire;
use App\Data\Services\HealthcheckSettings;
use App\Enums\HealthcheckType;
use Spatie\LaravelData\Data;

/**
 * NodeState workload `health`: the daemon's external HTTP/TCP probe.
 * `host` (feature `probeHost`) is sent as the Host header of http probes,
 * with X-Forwarded-Proto: https; `restartAfter` (feature `livenessRestart`,
 * 1m to 1h) restarts a serving replica whose probe keeps failing; `port`
 * (feature `probePort`, D137) is the container port probed instead of the
 * workload's. The renderer sets them; FeatureGate drops host and
 * restartAfter for older servers, and the renderer probes the workload's
 * port over TCP instead of a port an older server can't take.
 */
final class HealthSpec extends Data
{
    public function __construct(
        public string $type,
        public string $startPeriod,
        public string $interval,
        public string $timeout,
        public int $failureThreshold,
        public ?string $path = null,
        public ?string $expectStatus = null,
        public ?string $host = null,
        public ?string $restartAfter = null,
        public ?int $port = null,
    ) {}

    public static function fromSettings(HealthcheckSettings $settings): ?self
    {
        return match ($settings->type) {
            HealthcheckType::None => null,
            HealthcheckType::Tcp => new self('tcp', "{$settings->startPeriodSeconds}s", "{$settings->intervalSeconds}s", "{$settings->timeoutSeconds}s", $settings->failureThreshold, port: $settings->port),
            HealthcheckType::Http => new self('http', "{$settings->startPeriodSeconds}s", "{$settings->intervalSeconds}s", "{$settings->timeoutSeconds}s", $settings->failureThreshold, $settings->path, $settings->expectStatus, port: $settings->port),
        };
    }

    public static function fromProtocol(object $wire): self
    {
        return new self(
            Wire::string($wire, 'type'),
            Wire::string($wire, 'startPeriod'),
            Wire::string($wire, 'interval'),
            Wire::string($wire, 'timeout'),
            Wire::int($wire, 'failureThreshold'),
            Wire::nullableString($wire, 'path'),
            Wire::nullableString($wire, 'expectStatus'),
            Wire::nullableString($wire, 'host'),
            Wire::nullableString($wire, 'restartAfter'),
            Wire::nullableInt($wire, 'port'),
        );
    }

    /**
     * @return array<string, string|int>
     */
    public function toProtocol(): array
    {
        return array_filter([
            'type' => $this->type,
            'path' => $this->path,
            'expectStatus' => $this->expectStatus,
            'startPeriod' => $this->startPeriod,
            'interval' => $this->interval,
            'timeout' => $this->timeout,
            'failureThreshold' => $this->failureThreshold,
            'host' => $this->host,
            'restartAfter' => $this->restartAfter,
            'port' => $this->port,
        ], static fn (string|int|null $value): bool => $value !== null);
    }
}
