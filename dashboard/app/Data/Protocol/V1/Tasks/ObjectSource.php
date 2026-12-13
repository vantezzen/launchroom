<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Data\Protocol\V1\Sealed;
use Spatie\LaravelData\Data;

/**
 * Where an object copy reads (protocol ObjectSource, D144): an S3 bucket
 * (`s3`: endpoint, optional API path, region, bucket, prefix; keys sealed to
 * the server and task as SOURCE_ACCESS_KEY_ID, SOURCE_SECRET_ACCESS_KEY and
 * optionally SOURCE_SESSION_TOKEN, none for a public bucket), or public
 * URLs (`urls`): every distinct value of a text column of `database` that
 * starts with one of `prefixes`, downloaded from its own address, or a
 * bucket of a workload on the server (`workload`, D150, feature
 * objectCopyBackings): read on its container address at `port` with the
 * keys its own env holds under `accessKeyEnv` and `secretKeyEnv`.
 */
final class ObjectSource extends Data
{
    /**
     * @param  's3'|'urls'|'workload'  $kind
     * @param  list<string>|null  $prefixes
     */
    public function __construct(
        public string $kind,
        public ?string $endpoint = null,
        public ?string $path = null,
        public ?string $region = null,
        public ?string $bucket = null,
        public ?string $prefix = null,
        public ?bool $pathStyle = null,
        public ?Sealed $credentials = null,
        public ?UrlDatabase $database = null,
        public ?array $prefixes = null,
        public ?string $workload = null,
        public ?int $port = null,
        public ?string $accessKeyEnv = null,
        public ?string $secretKeyEnv = null,
    ) {}

    /** A bucket of a Bucket service on the server (D150). */
    public static function workload(string $workload, int $port, string $region, string $accessKeyEnv, string $secretKeyEnv, string $bucket, ?string $prefix = null): self
    {
        return new self(
            kind: 'workload',
            region: $region,
            bucket: $bucket,
            prefix: $prefix,
            workload: $workload,
            port: $port,
            accessKeyEnv: $accessKeyEnv,
            secretKeyEnv: $secretKeyEnv,
        );
    }

    public static function s3(string $endpoint, ?string $path, string $region, string $bucket, ?string $prefix, bool $pathStyle, ?string $sealedCredentials): self
    {
        return new self(
            kind: 's3',
            endpoint: $endpoint,
            path: $path,
            region: $region,
            bucket: $bucket,
            prefix: $prefix,
            pathStyle: $pathStyle ?: null,
            credentials: $sealedCredentials !== null ? new Sealed($sealedCredentials) : null,
        );
    }

    /**
     * @param  list<string>  $prefixes
     */
    public static function urls(UrlDatabase $database, array $prefixes): self
    {
        return new self(kind: 'urls', database: $database, prefixes: $prefixes);
    }
}
