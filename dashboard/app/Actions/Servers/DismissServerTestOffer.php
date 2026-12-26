<?php

declare(strict_types=1);

namespace App\Actions\Servers;

use App\Models\Server;

/**
 * "Not now" on the one-time offer to test a server that just connected
 * (D168). The server page's Server test section stays.
 */
final readonly class DismissServerTestOffer
{
    public function handle(Server $server): void
    {
        if ($server->server_test_dismissed_at === null) {
            $server->forceFill(['server_test_dismissed_at' => now()])->save();
        }
    }
}
