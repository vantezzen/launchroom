<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Servers\Host\HostHardeningData;
use App\Data\Servers\ServerHardeningData;
use App\Enums\DaemonFeature;
use App\Enums\Servers\HardeningState;
use App\Models\Server;

/**
 * The basic hardening the installer offers (D164: automatic security
 * updates, fail2ban for SSH) as the server's launchroomd last saw it.
 * Nothing on a Mac, where it doesn't apply.
 */
final readonly class ServerHardening
{
    public function for(Server $server): ?ServerHardeningData
    {
        if ($server->facts->os === 'darwin') {
            return null;
        }

        $health = $server->host_status?->health;

        if ($health?->collectedAt === null) {
            return new ServerHardeningData(null, null, 'Not reported yet');
        }

        if (! $server->supportsDaemonFeature(DaemonFeature::HardeningStatus)) {
            return new ServerHardeningData(null, null, 'Unknown', 'Update launchroom on this server to see it');
        }

        $hardening = $health->hardening;

        if (! $hardening instanceof HostHardeningData) {
            return new ServerHardeningData(null, null, 'Unknown', 'launchroom can’t see this server’s services');
        }

        return new ServerHardeningData($hardening->securityUpdates, $hardening->fail2ban, ...$this->words($hardening->securityUpdates, $hardening->fail2ban));
    }

    /**
     * @return array{string, ?string}
     */
    private function words(HardeningState $updates, HardeningState $fail2ban): array
    {
        $on = HardeningState::On;
        $off = HardeningState::Off;
        $fail2banWord = $fail2ban === $on ? 'fail2ban on' : 'fail2ban off';

        return match (true) {
            $updates === $on && $fail2ban === $on => ['Security updates and fail2ban on', null],
            $updates === $off && $fail2ban === $off => ['Not set up', 'No automatic security updates, no fail2ban'],
            $updates === HardeningState::Unknown => [ucfirst($fail2banWord), 'Security updates are only checked on Debian and Ubuntu'],
            default => [sprintf('Security updates %s, %s', $updates === $on ? 'on' : 'off', $fail2banWord), null],
        };
    }
}
