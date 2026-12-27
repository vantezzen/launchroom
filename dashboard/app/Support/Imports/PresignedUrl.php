<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Imports\SourceBackupStorage;
use App\Support\S3\SigV4;
use DateTimeInterface;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * A presigned GET URL for a dump a source wrote to its S3 bucket (docs/25
 * §4.1, query-string SigV4): made right before the db_import task, sealed
 * into it as SOURCE_URL and never stored. The URL carries a signature, so
 * it is a secret until it expires.
 *
 * https://docs.aws.amazon.com/AmazonS3/latest/API/sigv4-query-string-auth.html
 */
final class PresignedUrl
{
    /** S3 allows at most 7 days. */
    public const int MAX_SECONDS = 604800;

    /**
     * @throws InvalidArgumentException when the endpoint isn't an http(s) URL or the expiry is out of range
     */
    public static function get(
        SourceBackupStorage $storage,
        #[SensitiveParameter] string $accessKey,
        #[SensitiveParameter] string $secretKey,
        string $objectKey,
        DateTimeInterface $now,
        int $expiresSeconds,
    ): string {
        if ($expiresSeconds < 1 || $expiresSeconds > self::MAX_SECONDS) {
            throw new InvalidArgumentException('A presigned URL lives 1 second to 7 days.');
        }

        $endpoint = parse_url(rtrim($storage->endpoint, '/'));
        $scheme = is_array($endpoint) ? strtolower($endpoint['scheme'] ?? '') : '';
        $host = is_array($endpoint) ? strtolower($endpoint['host'] ?? '') : '';

        if (! in_array($scheme, ['https', 'http'], true) || $host === '' || $storage->bucket === '') {
            throw new InvalidArgumentException('The backup destination needs an http(s) endpoint and a bucket.');
        }

        $port = isset($endpoint['port']) ? ':'.$endpoint['port'] : '';
        $base = rtrim($endpoint['path'] ?? '', '/');
        $key = ltrim($objectKey, '/');

        [$authority, $path] = $storage->pathStyle
            ? [$host.$port, "{$base}/{$storage->bucket}/{$key}"]
            : ["{$storage->bucket}.{$host}{$port}", "{$base}/{$key}"];

        $region = $storage->region !== null && $storage->region !== '' ? $storage->region : 'us-east-1';
        $amzDate = gmdate('Ymd\THis\Z', $now->getTimestamp());
        $date = substr($amzDate, 0, 8);
        $scope = "{$date}/{$region}/s3/aws4_request";

        $query = [
            'X-Amz-Algorithm' => SigV4::ALGORITHM,
            'X-Amz-Credential' => "{$accessKey}/{$scope}",
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $expiresSeconds,
            'X-Amz-SignedHeaders' => 'host',
        ];

        $canonicalRequest = implode("\n", [
            'GET',
            SigV4::canonicalPath($path),
            SigV4::canonicalQuery($query),
            "host:{$authority}\n",
            'host',
            'UNSIGNED-PAYLOAD',
        ]);
        $stringToSign = implode("\n", [SigV4::ALGORITHM, $amzDate, $scope, hash('sha256', $canonicalRequest)]);

        $signingKey = hash_hmac('sha256', $date, 'AWS4'.$secretKey, true);
        $signingKey = hash_hmac('sha256', $region, $signingKey, true);
        $signingKey = hash_hmac('sha256', 's3', $signingKey, true);
        $signingKey = hash_hmac('sha256', 'aws4_request', $signingKey, true);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);

        return "{$scheme}://{$authority}".SigV4::canonicalPath($path).'?'.SigV4::canonicalQuery($query).'&X-Amz-Signature='.$signature;
    }
}
