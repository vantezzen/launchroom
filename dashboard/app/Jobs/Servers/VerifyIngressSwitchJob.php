<?php

declare(strict_types=1);

namespace App\Jobs\Servers;

use App\Actions\Servers\Ingress\VerifyIngressSwitch;
use App\Data\Servers\IngressSwitchProbeData;
use App\Models\Server;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The signed check after "Switch now" (D141), off the request path. Up to
 * three attempts five seconds apart (the edge may still be binding, a NAT
 * may need a moment); the last failure returns the server to standby.
 * Dispatched by every report while the switch is open: unique per server.
 */
#[Timeout(60)]
#[Tries(3)]
#[UniqueFor(120)]
final class VerifyIngressSwitchJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const int RETRY_SECONDS = 5;

    public function __construct(
        public readonly int $serverId,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->serverId;
    }

    public function handle(VerifyIngressSwitch $verify): void
    {
        $server = Server::query()->whereKey($this->serverId)->first();

        if (! $server instanceof Server) {
            return;
        }

        $result = $verify->handle($server, $this->attempts() >= 3);

        if ($result instanceof IngressSwitchProbeData && ! $result->ok && $this->attempts() < 3) {
            $this->release(self::RETRY_SECONDS);
        }
    }
}
