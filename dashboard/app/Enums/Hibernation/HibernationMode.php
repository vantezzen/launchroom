<?php

declare(strict_types=1);

namespace App\Enums\Hibernation;

/**
 * A service's hibernation mode (docs/24 §2.1), applied at once like the
 * firewall mode: not staged, no deploy.
 */
enum HibernationMode: string
{
    case Off = 'off';
    case WakeScreen = 'wake_screen';
    case Hold = 'hold';

    public function label(): string
    {
        return match ($this) {
            self::Off => 'Off',
            self::WakeScreen => 'On, with a wake screen',
            self::Hold => 'On, requests wait',
        };
    }

    public function isOn(): bool
    {
        return $this !== self::Off;
    }

    /** The highest start-to-ready time that is fine without a note (docs/24 §3.4). */
    public function fineStartMs(): int
    {
        return $this === self::Hold ? 5_000 : 20_000;
    }

    /** Above this start-to-ready time the mode is blocked. */
    public function blockedStartMs(): int
    {
        return $this === self::Hold ? 20_000 : 90_000;
    }
}
