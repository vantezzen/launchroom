<?php

declare(strict_types=1);

namespace App\Listeners\Alerts;

use App\Actions\Alerts\RaiseAlert;
use App\Actions\Alerts\ResolveAlert;
use App\Data\Alerts\AlertSignal;
use App\Data\Storage\DataRescueData;
use App\Enums\Alerts\AlertRule;
use App\Enums\ServerStatus;
use App\Enums\Storage\RescueKind;
use App\Events\ServerStatusChanged;
use App\Models\Server;
use App\Queries\Storage\DataRescues;
use App\Support\Links;
use Throwable;

/**
 * `server_offline` (docs/15 §3.4): a server without contact for 5 minutes
 * (status offline) raises an alert; online again resolves it; a revoked
 * server's alert resolves quietly.
 */
final readonly class RaiseServerOfflineAlerts
{
    public function __construct(
        private RaiseAlert $raise,
        private ResolveAlert $resolve,
    ) {}

    public function handle(ServerStatusChanged $event): void
    {
        if (! in_array($event->to, [ServerStatus::Offline, ServerStatus::Online, ServerStatus::Revoked], true)) {
            return;
        }

        try {
            $this->apply($event);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Why, when the dashboard knows: it refused the server's correctly signed
     * requests (clock skew, revoked key, certificate).
     */
    private function summary(Server $server): string
    {
        $rejection = $server->last_rejection;
        $base = 'It has not been in touch for 5 minutes. Apps with replicas on other servers keep serving.'.$this->rescues($server);

        if ($rejection === null || ! $rejection->current($server->last_report_at)) {
            return mb_substr($base, 0, 900).' The server page lists what to check.';
        }

        $why = $rejection->explain();

        return mb_substr("{$base} {$why['title']}. {$why['detail']}", 0, 1000);
    }

    /** Services whose data another server can use, before anyone reaches for a backup (D170). */
    private function rescues(Server $server): string
    {
        $lines = array_map(static fn (DataRescueData $rescue): string => match ($rescue->kind) {
            RescueKind::Service => ' The data of '.implode(', ', $rescue->services)." is still on {$rescue->storage}: start it on another server from the server page.",
            RescueKind::Disk => ' The data of '.implode(', ', $rescue->services)." is on the disk {$rescue->storage}, which you can move to another server.",
        }, array_slice(DataRescues::on($server), 0, 3));

        return implode('', $lines);
    }

    private function apply(ServerStatusChanged $event): void
    {
        $server = Server::query()->whereKey($event->serverId)->with('team')->first();

        if (! $server instanceof Server) {
            return;
        }

        $subject = 'server:'.$server->public_id;

        match ($event->to) {
            ServerStatus::Online => $this->resolve->handle($server->team_id, AlertRule::ServerOffline, $subject, "{$server->name} is back online."),
            ServerStatus::Revoked => $this->resolve->handle($server->team_id, AlertRule::ServerOffline, $subject, "{$server->name} was removed.", notify: false),
            default => $this->raise->handle(new AlertSignal(
                team: $server->team,
                rule: AlertRule::ServerOffline,
                subject: $subject,
                title: "{$server->name} is offline",
                summary: $this->summary($server),
                href: Links::server($server),
                server: $server,
                facts: array_filter(['Last seen' => $server->last_seen_at?->toDayDateTimeString()], static fn (?string $v): bool => $v !== null),
            )),
        };
    }
}
