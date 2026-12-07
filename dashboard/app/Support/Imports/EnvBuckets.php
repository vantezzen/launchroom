<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Imports\SourceBucket;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\SourceBucketKind;
use App\Support\Protocol\Grammar;

/**
 * Object storage a service is configured for through its variables (D144,
 * docs/25 §4.5): the S3 settings every SDK reads (AWS, R2, Railway Storage
 * Buckets, Tigris, MinIO), and a Vercel Blob store's public files. Pure:
 * values are read from the run's vault, the result holds only addresses
 * and the vault refs of the keys.
 */
final class EnvBuckets
{
    /** Names per role, most specific first. The bare ones count only next to an access key. */
    private const array ROLES = [
        'bucket' => ['S3_BUCKET', 'S3_BUCKET_NAME', 'AWS_S3_BUCKET', 'AWS_BUCKET', 'AWS_BUCKET_NAME', 'R2_BUCKET', 'R2_BUCKET_NAME', 'BUCKET_NAME', 'BUCKET'],
        'endpoint' => ['S3_ENDPOINT', 'S3_ENDPOINT_URL', 'AWS_ENDPOINT_URL_S3', 'AWS_ENDPOINT_URL', 'AWS_ENDPOINT', 'AWS_S3_ENDPOINT', 'R2_ENDPOINT', 'ENDPOINT'],
        'access' => ['S3_ACCESS_KEY_ID', 'S3_ACCESS_KEY', 'AWS_ACCESS_KEY_ID', 'R2_ACCESS_KEY_ID', 'ACCESS_KEY_ID'],
        'secret' => ['S3_SECRET_ACCESS_KEY', 'S3_SECRET_KEY', 'AWS_SECRET_ACCESS_KEY', 'R2_SECRET_ACCESS_KEY', 'SECRET_ACCESS_KEY'],
        'region' => ['S3_REGION', 'AWS_REGION', 'AWS_DEFAULT_REGION', 'R2_REGION', 'REGION'],
        'pathStyle' => ['S3_FORCE_PATH_STYLE', 'AWS_S3_FORCE_PATH_STYLE', 'S3_USE_PATH_STYLE_ENDPOINT', 'AWS_USE_PATH_STYLE_ENDPOINT'],
    ];

    private const array BARE = ['BUCKET', 'ENDPOINT', 'REGION', 'ACCESS_KEY_ID', 'SECRET_ACCESS_KEY'];

    /**
     * The service's buckets, each with the variables that configure it
     * (`key => role`; roles bucket, endpoint, access, secret, region).
     *
     * @param  list<SourceVariable>  $variables
     * @return list<array{bucket: SourceBucket, roles: array<string, string>}>
     */
    public static function detect(string $serviceRef, array $variables, SealedValues $values): array
    {
        $byKey = [];

        foreach ($variables as $variable) {
            if (! $variable->preview) {
                $byKey[$variable->key] = $variable;
            }
        }

        $found = [];
        $s3 = self::s3($serviceRef, $byKey, $values);

        if ($s3 !== null) {
            $found[] = $s3;
        }

        $blob = self::vercelBlob($serviceRef, $byKey, $values);

        if ($blob !== null) {
            $found[] = $blob;
        }

        return $found;
    }

    /**
     * A ref two services of a project share when they use the same bucket.
     */
    public static function ref(string $endpoint, string $bucket, string $prefix = ''): string
    {
        return 's3:'.substr(hash('sha256', $endpoint.'|'.$bucket.'|'.$prefix), 0, 16);
    }

    /**
     * A bucket name launchroom's Bucket service accepts (S3 grammar: 3 to 63
     * lowercase letters, digits, dots and hyphens), close to $name.
     */
    public static function targetName(string $name): string
    {
        $clean = trim((string) preg_replace('/[^a-z0-9.-]+/', '-', mb_strtolower($name)), '.-');
        $clean = substr($clean, 0, 63);
        $clean = rtrim($clean, '.-');

        if (strlen($clean) < 3) {
            $clean = str_pad($clean === '' ? 'files' : $clean, 3, '0');
        }

        return preg_match(Grammar::BUCKET, $clean) === 1 ? $clean : 'files';
    }

    /**
     * @param  array<string, SourceVariable>  $byKey
     * @return array{bucket: SourceBucket, roles: array<string, string>}|null
     */
    private static function s3(string $serviceRef, array $byKey, SealedValues $values): ?array
    {
        $picked = [];

        foreach (self::ROLES as $role => $names) {
            foreach ($names as $name) {
                if (isset($byKey[$name]) && $byKey[$name]->readable && $byKey[$name]->value !== null) {
                    $picked[$role] = $name;

                    break;
                }
            }
        }

        $hasKey = isset($picked['access'], $picked['secret']);

        foreach ($picked as $role => $name) {
            if (! $hasKey && in_array($name, self::BARE, true)) {
                unset($picked[$role]);
            }
        }

        if (! isset($picked['bucket'])) {
            return null;
        }

        $bucket = trim((string) $values->reveal($byKey[$picked['bucket']]->value));
        $region = isset($picked['region']) ? mb_strtolower(trim((string) $values->reveal($byKey[$picked['region']]->value))) : '';
        $region = preg_match(Grammar::REGION, $region) === 1 ? $region : '';
        $address = isset($picked['endpoint']) ? self::endpoint((string) $values->reveal($byKey[$picked['endpoint']]->value)) : null;

        if (isset($picked['endpoint']) && $address === null) {
            return null;
        }

        // Plain AWS: no endpoint variable, keys and a region.
        if ($address === null) {
            if (! $hasKey) {
                return null;
            }

            $address = ['endpoint' => 'https://s3.'.($region === '' ? 'us-east-1' : $region).'.amazonaws.com', 'path' => null];
        }

        // `bucket/prefix` in the bucket variable.
        [$name, $prefix] = array_pad(explode('/', $bucket, 2), 2, '');
        $prefix = $prefix === '' ? '' : rtrim($prefix, '/').'/';

        if (preg_match(Grammar::OBJECT_BUCKET, $name) !== 1 || ($prefix !== '' && preg_match(Grammar::OBJECT_PREFIX, $prefix) !== 1)) {
            return null;
        }

        $pathStyle = isset($picked['pathStyle']) && in_array(mb_strtolower(trim((string) $values->reveal($byKey[$picked['pathStyle']]->value))), ['1', 'true', 'yes'], true);
        $roles = array_flip(array_intersect_key($picked, array_flip(['bucket', 'endpoint', 'access', 'secret', 'region'])));

        return ['bucket' => new SourceBucket(
            ref: self::ref($address['endpoint'], $name, $prefix),
            name: $name,
            kind: SourceBucketKind::S3,
            endpoint: $address['endpoint'],
            path: $address['path'],
            region: $region === '' ? null : $region,
            bucket: $name,
            prefix: $prefix === '' ? null : $prefix,
            pathStyle: $pathStyle,
            accessKey: $hasKey ? $byKey[$picked['access']]->value : null,
            secretKey: $hasKey ? $byKey[$picked['secret']]->value : null,
            usedBy: [$serviceRef],
        ), 'roles' => $roles];
    }

    /**
     * `https://host[:port][/api/path]`: the endpoint and the S3 API's path.
     *
     * @return array{endpoint: string, path: string|null}|null
     */
    private static function endpoint(string $value): ?array
    {
        $value = rtrim(trim($value), '/');
        $value = str_contains($value, '://') ? $value : 'https://'.$value;
        $parts = parse_url($value);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['query'])) {
            return null;
        }

        $endpoint = mb_strtolower($parts['scheme'].'://'.$parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/' ? $parts['path'] : null;

        if (preg_match(Grammar::S3_ENDPOINT, $endpoint) !== 1 || ($path !== null && preg_match(Grammar::S3_PATH, $path) !== 1)) {
            return null;
        }

        return ['endpoint' => $endpoint, 'path' => $path];
    }

    /**
     * Vercel Blob: its listing API is the SDK's only, so the public files
     * are copied from the URLs the imported database holds. The store's
     * public host comes from the token (`vercel_blob_rw_<store>_…`). The
     * token stays a variable: private blobs keep working at Vercel.
     *
     * @param  array<string, SourceVariable>  $byKey
     * @return array{bucket: SourceBucket, roles: array<string, string>}|null
     */
    private static function vercelBlob(string $serviceRef, array $byKey, SealedValues $values): ?array
    {
        $token = isset($byKey['BLOB_READ_WRITE_TOKEN']) ? (string) $values->reveal($byKey['BLOB_READ_WRITE_TOKEN']->value) : '';

        if (preg_match('/^vercel_blob_rw_([A-Za-z0-9]{8,64})_/', $token, $match) !== 1) {
            return null;
        }

        $prefix = 'https://'.mb_strtolower($match[1]).'.public.blob.vercel-storage.com/';

        return ['bucket' => new SourceBucket(
            ref: 'blob:'.mb_strtolower($match[1]),
            name: 'Vercel Blob',
            kind: SourceBucketKind::Urls,
            public: true,
            publicUrl: $prefix,
            urlPrefixes: [$prefix],
            usedBy: [$serviceRef],
        ), 'roles' => []];
    }
}
