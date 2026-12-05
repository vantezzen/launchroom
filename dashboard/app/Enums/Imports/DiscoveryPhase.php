<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * What a reader is reading right now, for the progress line while a source
 * is discovered (docs/25 §2.2).
 */
enum DiscoveryPhase: string
{
    case Projects = 'projects';
    case Services = 'services';
    case Variables = 'variables';
    case Databases = 'databases';
    case Domains = 'domains';
    case Backups = 'backups';

    public function label(): string
    {
        return match ($this) {
            self::Projects => 'Reading projects',
            self::Services => 'Reading services',
            self::Variables => 'Reading variables',
            self::Databases => 'Reading databases',
            self::Domains => 'Reading domains',
            self::Backups => 'Reading backups',
        };
    }
}
