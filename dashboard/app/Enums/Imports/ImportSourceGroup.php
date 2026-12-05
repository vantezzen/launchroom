<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * The groups of the Source step's tiles (docs/25 §6.3): hosted platforms,
 * panels the user runs on their own servers, and a plain Docker host.
 */
enum ImportSourceGroup: string
{
    case Hosted = 'hosted';
    case Panel = 'panel';
    case Docker = 'docker';

    public function label(): string
    {
        return match ($this) {
            self::Hosted => 'Hosted platforms',
            self::Panel => 'Self-hosted panels',
            self::Docker => 'A Docker host',
        };
    }

    public static function of(ImportSourceKind $kind): self
    {
        return match (true) {
            $kind === ImportSourceKind::DockerHost => self::Docker,
            $kind->selfHosted() => self::Panel,
            default => self::Hosted,
        };
    }
}
