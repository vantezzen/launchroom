<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Data\Protocol\V1\FileDetails;
use App\Enums\Backups\FileDetailsMissing;
use App\Enums\ServiceKind;
use App\Models\ServiceInstance;
use App\Models\Transfers\DataExportRun;
use App\Models\Transfers\DataImportRun;

/**
 * What people read when a volume's file details are missing (docs/14 §9.12).
 * Buckets keep content types and custom metadata there. Few other programs use them.
 */
final class FileDetailsWords
{
    /** About a file or snapshot without them; $what is "backup" or "download". */
    public static function without(?FileDetailsMissing $missing, ServiceInstance $instance, string $what = 'backup'): ?string
    {
        return $missing instanceof FileDetailsMissing ? "This {$what} has no ".self::details($instance).'.' : null;
    }

    /** About data that was restored or imported. */
    public static function written(?FileDetailsMissing $missing, ServiceInstance $instance): ?string
    {
        return match ($missing) {
            null => null,
            FileDetailsMissing::NotInBackup => 'The backup had no '.self::details($instance).'.',
            FileDetailsMissing::NotCopied => self::matters($instance) ? 'The files came without '.self::details($instance).'.' : null,
            FileDetailsMissing::Unavailable => 'The files have no '.self::details($instance).', because the server couldn’t set them.',
        };
    }

    /** About data that was copied or moved from one place to another; null when nothing got lost. */
    public static function copied(ServiceInstance $instance, ?DataExportRun $export, ?DataImportRun $import): ?string
    {
        $lost = ($export instanceof DataExportRun ? $export->details_missing : null) ?? FileDetails::missing($import?->result?->fileDetails);

        return $lost instanceof FileDetailsMissing ? 'It came without '.self::details($instance).'.' : null;
    }

    public static function matters(ServiceInstance $instance): bool
    {
        return $instance->loadMissing('service')->service->kind === ServiceKind::Bucket;
    }

    private static function details(ServiceInstance $instance): string
    {
        return self::matters($instance) ? 'content types or custom metadata' : 'extended file attributes';
    }
}
