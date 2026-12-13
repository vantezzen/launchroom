<?php

declare(strict_types=1);

namespace App\Enums\StaticSites;

/**
 * Why an edge couldn't copy a static site's files (Report.staticSites[].failure, D149).
 */
enum StaticSiteFailure: string
{
    case Image = 'image';
    case NoRoot = 'no_root';
    case TooLarge = 'too_large';
    case TooManyFiles = 'too_many_files';
    case Disk = 'disk';
    case Internal = 'internal';

    /**
     * The deployment's failure in words. `internal` says what launchroomd
     * reported ($message), the others are fixed sentences.
     */
    public function sentence(string $server, string $root, ?string $message): string
    {
        return match ($this) {
            self::Image => 'An edge server couldn’t pull the build.',
            self::NoRoot => "The build has no folder {$root}.",
            self::TooLarge => 'The build output is larger than 1 GiB.',
            self::TooManyFiles => 'The build output has more than 100,000 files.',
            self::Disk => "{$server} doesn’t have enough free disk for the files.",
            self::Internal => $message !== null && $message !== '' ? "{$server} couldn’t copy the files: {$message}" : "{$server} couldn’t copy the files.",
        };
    }
}
