<?php

declare(strict_types=1);

namespace App\Drivers\StorageEngines;

use App\Data\Services\HealthcheckSettings;
use App\Drivers\DatabaseEngines\DriverVariable;
use App\Enums\StorageEngine;
use App\Support\Images\ImageReference;

/**
 * One S3 server a Bucket service runs (D144). Everything engine-specific
 * lives behind this interface, like the database engines (docs/10 §2.1
 * "Drivers"). The root keys are generated per environment and passed
 * through env, never argv.
 */
interface StorageEngineDriver
{
    public function engine(): StorageEngine;

    /**
     * Configured versions, newest first (config `launchroom.storage_engines`).
     *
     * @return list<string>
     */
    public function versions(): array;

    public function defaultVersion(): string;

    /** The digest-pinned upstream image; NodeStates render it through the mirror. */
    public function image(string $version): ImageReference;

    /** The S3 API's port inside the container. */
    public function port(): int;

    /** The region the server signs and answers with. */
    public function region(): string;

    /** Where the objects volume is mounted. */
    public function volumeMountPath(): string;

    /**
     * argv overriding the image CMD.
     *
     * @return list<string>
     */
    public function args(): array;

    /** The env variables holding the root keys (`WorkloadSpec.buckets`). */
    public function accessKeyEnv(): string;

    public function secretKeyEnv(): string;

    /**
     * Variables created for every environment: the generated root keys and
     * the exported connection variables.
     *
     * @return list<DriverVariable>
     */
    public function variables(): array;

    /**
     * Variables a canvas connection injects into the consumer, as
     * references to $slug.
     *
     * @return array<string, string>
     */
    public function connectionVariables(string $slug): array;

    public function health(): HealthcheckSettings;

    /**
     * Capabilities beyond cap-drop ALL (docs/03 §8).
     *
     * @return list<string>
     */
    public function capabilities(): array;
}
