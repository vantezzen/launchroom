<?php

declare(strict_types=1);

namespace App\Enums\Security;

/**
 * Where a firewall exception came from (docs/22 §6.4, D137): added by a
 * person (by hand or from a blocked request), or brought by the template
 * that created the service.
 */
enum WafExclusionOrigin: string
{
    case Manual = 'manual';
    case Template = 'template';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Added by hand',
            self::Template => 'From the template',
        };
    }
}
