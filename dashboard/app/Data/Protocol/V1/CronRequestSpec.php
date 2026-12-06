<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Data;

/**
 * NodeState `cronRequests[]` (feature `cronRequest`, D139): a request-path
 * cron on this server. launchroomd requests `path` on a ready serving
 * workload of `target` (the cron's app) in the same environment on this
 * server, at its private address and port, at every due minute of
 * `schedule`. `id` is the cron's placement workload id: its events,
 * status and `cron_runs` use it. `sealedHeaders` is the base64
 * crypto_box_seal of `{serverId, workloadId, headers}`; sealing is
 * randomized, so `headersFingerprint` stands in for it when hashing.
 */
final class CronRequestSpec extends Data
{
    /**
     * @param  array{cron: string, timeZone: string, timeoutSeconds?: int}  $schedule
     */
    public function __construct(
        public string $id,
        public string $service,
        public string $environment,
        public string $deployment,
        public string $target,
        public string $method,
        public string $path,
        public array $schedule,
        public ?string $host = null,
        public ?string $sealedHeaders = null,
        public ?string $headersFingerprint = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toProtocol(): array
    {
        return $this->wire($this->sealedHeaders === null ? null : ['sealed' => $this->sealedHeaders]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toFingerprint(): array
    {
        return $this->wire($this->sealedHeaders === null ? null : ['fingerprint' => $this->headersFingerprint]);
    }

    /**
     * @param  array<string, string|null>|null  $headers
     * @return array<string, mixed>
     */
    private function wire(?array $headers): array
    {
        return [
            'id' => $this->id,
            'service' => $this->service,
            'environment' => $this->environment,
            'deployment' => $this->deployment,
            'target' => $this->target,
            'method' => $this->method,
            'path' => $this->path,
            ...($this->host !== null ? ['host' => $this->host] : []),
            ...($headers !== null ? ['headers' => $headers] : []),
            'schedule' => $this->schedule,
        ];
    }
}
