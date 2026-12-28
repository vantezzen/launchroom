<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Data\Protocol\V1\WatchdogSpec;
use App\Enums\Alerts\AlertChannelKind;
use App\Enums\DaemonFeature;
use App\Enums\ServerStatus;
use App\Models\Alerts\AlertChannel;
use App\Models\Server;
use App\Services\Crypto\SealedColumns;
use App\Services\Mail\InstanceMail;
use App\Support\Crypto\IngressSecretSealer;
use App\Support\Protocol\Grammar;
use SensitiveParameter;

/**
 * `system.watchdog` of a server's NodeState (D90, OD7): the control-plane
 * server watches the dashboard (`control_plane`) and one peer server
 * watches from outside (`peer`): online, not the control plane, the
 * control-plane server's team, the newest launchroom version that has the
 * `watchdog` feature (oldest id on a tie). Both get the instance's fallback
 * channel (`alert_channels.fallback`, at most one, a channel of the
 * control-plane server's team), its secret sealed to the server:
 *
 * - webhook, Slack, Discord: `{url}`;
 * - email: the dashboard's SMTP server, or the SMTP server of the provider
 *   it sends through (InstanceMail::relay(), D175), as `smtp {host, port, from, to}`, the password and
 *   user name sealed.
 *
 * Without a usable channel the role is still rendered (the watchdog
 * restarts hung services) with no fallback.
 */
final readonly class FallbackWatchdog
{
    public const int MAX_RECIPIENTS = 5;

    public function __construct(
        private SealedColumns $sealed,
        private InstanceMail $mail,
    ) {}

    public function for(Server $server): ?WatchdogSpec
    {
        // An older launchroomd would drop it anyway (FeatureGate); nothing is sealed for it.
        $role = $server->supportsDaemonFeature(DaemonFeature::Watchdog) ? $this->role($server) : null;

        if ($role === null) {
            return null;
        }

        $channel = $this->channel();

        if (! $channel instanceof AlertChannel || $channel->team_id !== $server->team_id) {
            return new WatchdogSpec($role);
        }

        $values = $this->values($channel);
        $smtp = $channel->kind === AlertChannelKind::Email ? $this->smtp($channel) : null;

        if ($values === null || ($channel->kind === AlertChannelKind::Email && $smtp === null)) {
            return new WatchdogSpec($role);
        }

        return new WatchdogSpec(
            role: $role,
            fallbackKind: $channel->kind->value,
            fallbackSecretSealed: IngressSecretSealer::seal($server->sealing_public_key, $server->public_id, IngressSecretSealer::FALLBACK_CHANNEL, $values),
            // Secret-free: changes when the channel's secret changes.
            fallbackSecretFingerprint: hash('sha256', $channel->public_id.'|'.$this->fingerprint($values)),
            smtp: $smtp,
            allowPrivateHosts: $channel->allow_private_hosts,
            serverLabel: mb_substr($server->name, 0, 128),
        );
    }

    /**
     * The servers whose NodeState carries a watchdog (the control plane and its peer).
     *
     * @return list<int>
     */
    public function servers(): array
    {
        $controlPlane = $this->controlPlane();

        return array_values(array_filter([$controlPlane?->id, $controlPlane instanceof Server ? $this->peer($controlPlane)?->id : null], is_int(...)));
    }

    /**
     * The server that notices when the dashboard's own server is gone: the
     * peer, or null when nothing outside it runs.
     */
    public function outsideServer(): ?Server
    {
        $controlPlane = $this->controlPlane();

        return $controlPlane instanceof Server ? $this->peer($controlPlane) : null;
    }

    /**
     * Whether an email channel can be the fallback: the dashboard's mail
     * settings come with an SMTP login (every provider's do).
     */
    public function smtpAvailable(): bool
    {
        return $this->mail->relay() !== null;
    }

    /**
     * @return 'control_plane'|'peer'|null
     */
    private function role(Server $server): ?string
    {
        if ($server->is_control_plane) {
            return 'control_plane';
        }

        $controlPlane = $this->controlPlane();

        return $controlPlane instanceof Server && $this->peer($controlPlane)?->id === $server->id ? 'peer' : null;
    }

    private function controlPlane(): ?Server
    {
        return Server::query()->controlPlane()->orderBy('id')->first();
    }

    private function peer(Server $controlPlane): ?Server
    {
        $candidates = Server::query()
            ->where('team_id', $controlPlane->team_id)
            ->where('is_control_plane', false)
            ->where('status', ServerStatus::Online->value)
            ->orderBy('id')
            ->get()
            ->filter(static fn (Server $server): bool => $server->supportsDaemonFeature(DaemonFeature::Watchdog))
            ->values()
            ->all();

        usort($candidates, static fn (Server $a, Server $b): int => version_compare(ltrim($b->daemon_version ?? '0', 'v'), ltrim($a->daemon_version ?? '0', 'v')) ?: $a->id <=> $b->id);

        return $candidates[0] ?? null;
    }

    private function channel(): ?AlertChannel
    {
        return AlertChannel::query()->where('fallback', true)->where('enabled', true)->orderBy('id')->first();
    }

    /**
     * @return array<string, string>|null
     */
    private function values(AlertChannel $channel): ?array
    {
        if ($channel->kind->hasSecret()) {
            $url = $this->sealed->revealJson($channel, 'secret')['url'] ?? null;

            return is_string($url) && $url !== '' ? ['url' => $url] : null;
        }

        $config = $this->mail->relay();

        if ($config === null) {
            return null;
        }

        return array_filter(['password' => $config['password'], 'username' => $config['username']], static fn (string $value): bool => $value !== '') ?: null;
    }

    /**
     * @return array{host: string, port: int, from: string, to: list<string>}|null
     */
    private function smtp(AlertChannel $channel): ?array
    {
        $config = $this->mail->relay();
        $to = array_values(array_filter($channel->recipients ?? [], static fn (string $address): bool => preg_match(Grammar::EMAIL, $address) === 1));

        if ($config === null || $to === []) {
            return null;
        }

        return ['host' => $config['host'], 'port' => $config['port'], 'from' => $config['from'], 'to' => array_slice($to, 0, self::MAX_RECIPIENTS)];
    }

    /**
     * @param  array<string, string>  $values
     */
    private function fingerprint(#[SensitiveParameter] array $values): string
    {
        ksort($values);

        return hash_hmac('sha256', (string) json_encode($values), config()->string('app.key'));
    }
}
