<?php

declare(strict_types=1);

namespace App\Enums;

use App\Data\Services\BucketSource;
use App\Data\Services\DatabaseSource;
use App\Data\Services\GitSource;
use App\Data\Services\ImageSource;

/**
 * The `type` discriminator of a stored service source (`services.source`,
 * revision specs). Values are stored: never rename a case value.
 */
enum ServiceSourceType: string
{
    case Git = 'git';
    case Image = 'image';
    case Database = 'database';
    /** A Bucket service's storage engine and buckets (D144). */
    case Bucket = 'bucket';

    /**
     * @return class-string<GitSource|ImageSource|DatabaseSource|BucketSource>
     */
    public function sourceClass(): string
    {
        return match ($this) {
            self::Git => GitSource::class,
            self::Image => ImageSource::class,
            self::Database => DatabaseSource::class,
            self::Bucket => BucketSource::class,
        };
    }
}
