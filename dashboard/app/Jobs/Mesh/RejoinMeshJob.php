<?php

declare(strict_types=1);

namespace App\Jobs\Mesh;

use App\Actions\Mesh\RejoinMesh;
use App\Services\Mesh\Exceptions\HeadscaleUnavailable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A server reported that it needs a new login for the private network.
 * RejoinMesh checks everything again; while Headscale is unreachable the
 * next report asks once more, and that doesn't count as a try.
 */
#[Timeout(120)]
#[Tries(1)]
#[UniqueFor(120)]
final class RejoinMeshJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public readonly int $serverId,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->serverId;
    }

    public function handle(RejoinMesh $rejoin): void
    {
        try {
            $rejoin->handle($this->serverId);
        } catch (HeadscaleUnavailable) {
            // MaintainMesh records it for the owner.
        }
    }
}
