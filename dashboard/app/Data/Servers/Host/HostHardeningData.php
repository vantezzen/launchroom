<?php

declare(strict_types=1);

namespace App\Data\Servers\Host;

use App\Enums\Servers\HardeningState;
use Spatie\LaravelData\Data;

/** Report.host.health.hardening: automatic security updates and fail2ban (D164). */
final class HostHardeningData extends Data
{
    public function __construct(
        public HardeningState $securityUpdates,
        public HardeningState $fail2ban,
    ) {}

    public static function fromProtocol(mixed $group): ?self
    {
        if (! is_array($group)) {
            return null;
        }

        $updates = HardeningState::tryFrom(is_string($group['securityUpdates'] ?? null) ? $group['securityUpdates'] : '');
        $fail2ban = HardeningState::tryFrom(is_string($group['fail2ban'] ?? null) ? $group['fail2ban'] : '');

        return $updates instanceof HardeningState && $fail2ban instanceof HardeningState ? new self($updates, $fail2ban) : null;
    }
}
