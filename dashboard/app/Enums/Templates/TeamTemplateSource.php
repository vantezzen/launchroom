<?php

declare(strict_types=1);

namespace App\Enums\Templates;

/**
 * Where a team's own template came from (D136): a file someone uploaded,
 * YAML pasted into the sheet, or an https address launchroom reads it from
 * (and can check again for a newer version).
 */
enum TeamTemplateSource: string
{
    case Upload = 'upload';
    case Paste = 'paste';
    case Url = 'url';

    public function label(): string
    {
        return match ($this) {
            self::Upload => 'Uploaded',
            self::Paste => 'Pasted',
            self::Url => 'From a URL',
        };
    }
}
