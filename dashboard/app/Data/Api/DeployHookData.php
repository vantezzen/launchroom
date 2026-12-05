<?php

declare(strict_types=1);

namespace App\Data\Api;

use App\Models\DeployHook;
use Spatie\LaravelData\Data;

/**
 * A deploy hook on Tokens & CLI (docs/16 §1.5), never its secret: what it
 * deploys, who made it, when it was last called.
 */
final class DeployHookData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public string $hint,
        public string $projectName,
        public string $environmentName,
        public string $serviceName,
        public ?string $createdBy,
        public ?string $lastUsedAt,
        public ?string $lastUsedIp,
        public string $createdAt,
    ) {}

    /** Needs serviceInstance.service, serviceInstance.environment.project and creator. */
    public static function fromHook(DeployHook $hook): self
    {
        $instance = $hook->serviceInstance;

        return new self(
            id: $hook->public_id,
            name: $hook->name,
            hint: $hook->hint,
            projectName: $instance->environment->project->name,
            environmentName: $instance->environment->name,
            serviceName: $instance->service->name,
            createdBy: $hook->creator?->name,
            lastUsedAt: $hook->last_used_at?->toIso8601String(),
            lastUsedIp: $hook->last_used_ip,
            createdAt: $hook->created_at?->toIso8601String() ?? '',
        );
    }
}
