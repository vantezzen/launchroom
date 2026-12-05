<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What an update of a service without volumes does when its server has no
 * room for a second copy next to the running one (docs/04 §8 "Short gap",
 * D118): the new version normally starts next to the old one, which needs
 * memory for both.
 */
enum ShortGapPolicy: string
{
    /** The deployment stops and asks: "Apply with a short gap" deploys again with one. */
    case Ask = 'ask';

    /** The old copy stops first, a few seconds offline, without asking. */
    case Allow = 'allow';

    /** Never offline: the deployment fails until there is room. */
    case Never = 'never';

    public function label(): string
    {
        return match ($this) {
            self::Ask => 'Ask',
            self::Allow => 'Allow a short gap',
            self::Never => 'Never',
        };
    }
}
