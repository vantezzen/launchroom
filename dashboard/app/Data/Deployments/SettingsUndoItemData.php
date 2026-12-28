<?php

declare(strict_types=1);

namespace App\Data\Deployments;

use Spatie\LaravelData\Data;

final class SettingsUndoItemData extends Data
{
    public function __construct(
        /** The changed item (ChangeItem::$path), for a link to the setting. */
        public string $path,
        /** "Start command changed", "GREETING added". */
        public string $label,
    ) {}
}
