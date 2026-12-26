<?php

declare(strict_types=1);

namespace App\Data\Systems;

use App\Enums\DeviceKind;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use Spatie\LaravelData\Data;

/**
 * A server as the Handled for you view draws it (D167): its device render
 * with the status LED, name, status word and roles.
 */
final class HandledServerData extends Data
{
    /**
     * @param  list<ServerRole>  $roles
     */
    public function __construct(
        public string $id,
        public string $name,
        public ServerStatus $status,
        public DeviceKind $device,
        public array $roles,
        public bool $isControlPlane,
        /** Running service replicas placed on it. */
        public int $workloads,
        public string $href,
        /**
         * The CPU line (D168, workstream ST): "Gets its full CPU." below
         * the steal threshold, the notice's sentence above it. Null until
         * the server reports steal.
         */
        public ?HandledLineData $cpu = null,
    ) {}
}
