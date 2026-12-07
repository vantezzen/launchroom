<?php

declare(strict_types=1);

namespace App\Enums\Servers;

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;
use App\Enums\StatusTone;

/**
 * Where a side-by-side server's edge listens (D141, docs/05 §4.2):
 *
 *     standby → switching → public
 *                  ↓          ↓
 *               standby ← ← ←
 *
 * standby: loopback ports only, another proxy serves 80/443. switching: the
 * owner pressed Switch now; the edge loads 80/443 and the signed check runs.
 * public: launchroom serves 80/443. A blocked switch, a cancel and Switch
 * back return to standby.
 */
enum ServerIngressMode: string implements HasTransitionTable
{
    use HasTransitions;

    case Standby = 'standby';
    case Switching = 'switching';
    case Public = 'public';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Standby => [self::Switching],
            self::Switching => [self::Public, self::Standby],
            self::Public => [self::Standby],
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Standby => 'Beside another proxy',
            self::Switching => 'Switching',
            self::Public => 'Serving ports 80 and 443',
        };
    }

    public function tone(): StatusTone
    {
        return match ($this) {
            self::Standby => StatusTone::Staged,
            self::Switching => StatusTone::Progress,
            self::Public => StatusTone::Active,
        };
    }
}
