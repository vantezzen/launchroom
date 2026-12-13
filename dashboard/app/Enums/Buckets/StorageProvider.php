<?php

declare(strict_types=1);

namespace App\Enums\Buckets;

/**
 * The S3-compatible provider that keeps a Bucket service's files in an
 * environment (D150). Presets fill the endpoint and region; `other` is any
 * S3-compatible service. Display and defaults only: requests go to the
 * endpoint that was checked, whatever the preset.
 */
enum StorageProvider: string
{
    case R2 = 'r2';
    case S3 = 's3';
    case B2 = 'b2';
    case Hetzner = 'hetzner';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::R2 => 'Cloudflare R2',
            self::S3 => 'Amazon S3',
            self::B2 => 'Backblaze B2',
            self::Hetzner => 'Hetzner Object Storage',
            self::Other => 'S3-compatible storage',
        };
    }

    /** The logo kind (components/logo). */
    public function logo(): string
    {
        return match ($this) {
            self::R2 => 'cloudflare',
            self::S3, self::Other => 's3',
            self::B2 => 'backblaze',
            self::Hetzner => 'hetzner',
        };
    }

    /** The provider behind an S3 endpoint (imports); unknown hosts are `other`. */
    public static function fromEndpoint(string $endpoint): self
    {
        $host = strtolower((string) parse_url($endpoint, PHP_URL_HOST));

        return match (true) {
            str_ends_with($host, '.r2.cloudflarestorage.com') => self::R2,
            str_ends_with($host, '.amazonaws.com') => self::S3,
            str_ends_with($host, '.backblazeb2.com') => self::B2,
            str_ends_with($host, '.your-objectstorage.com') => self::Hetzner,
            default => self::Other,
        };
    }

    /**
     * Amazon S3 addresses buckets by host name; the others are reached in
     * the path just as well, which also keeps dotted bucket names working.
     */
    public function pathStyleByDefault(): bool
    {
        return $this !== self::S3;
    }
}
