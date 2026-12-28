<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Alerts\OutageCoverageData;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Alerts\FallbackWatchdog;
use App\Support\Git\WebhookReachability;
use Illuminate\Support\Facades\Gate;

/**
 * What Get started and Settings → Notifications say about the dashboard's
 * own outage (D181): alerts come from the dashboard, so a lone server can't
 * report that it is gone.
 */
final readonly class OutageCoverage
{
    public function __construct(
        private FallbackWatchdog $watchdog,
    ) {}

    /**
     * Null for anyone who can't act on it: not an instance owner, or a team
     * that doesn't have the dashboard's server.
     */
    public function for(User $user, Team $team): ?OutageCoverageData
    {
        if (! Gate::forUser($user)->allows('manageInstance')) {
            return null;
        }

        $server = Server::query()->controlPlane()->where('team_id', $team->id)->orderBy('id')->first();

        if (! $server instanceof Server) {
            return null;
        }

        $url = route('ready');

        return new OutageCoverageData(
            serverName: $server->name,
            outsideServerName: $this->watchdog->outsideServer()?->name,
            fallbackEmailAvailable: $this->watchdog->smtpAvailable(),
            monitorUrl: $url,
            publicAddress: WebhookReachability::isPublic($url),
        );
    }
}
