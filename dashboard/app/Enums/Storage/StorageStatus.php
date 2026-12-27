<?php

declare(strict_types=1);

namespace App\Enums\Storage;

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;

/**
 * Lifecycle of a storage (D170). `ready` means set up, not present: whether
 * the disk is there right now is {@see StorageState} per server.
 *
 *     setting_up → ready ⇄ detached → removed
 *         ⇅          └────────────────↗
 *       failed ─────────────────────↗
 */
enum StorageStatus: string implements HasTransitionTable
{
    use HasTransitions;

    case SettingUp = 'setting_up';
    case Failed = 'failed';
    case Ready = 'ready';
    /** The user released it; servers no longer get it declared. */
    case Detached = 'detached';
    case Removed = 'removed';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::SettingUp => [self::Ready, self::Failed],
            self::Failed => [self::SettingUp, self::Removed],
            self::Ready => [self::Detached, self::Removed],
            self::Detached => [self::Ready, self::Removed],
            self::Removed => [],
        };
    }
}
