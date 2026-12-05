<?php

declare(strict_types=1);

use App\Data\Imports\SourceBackupStorage;
use App\Support\Imports\PresignedUrl;
use Carbon\CarbonImmutable;

/*
| Presigned links to a source's backup files (docs/25 §4.1), checked
| against the example in AWS's query-string SigV4 documentation.
*/

test('the presigned URL matches the AWS documentation example', function (): void {
    $url = PresignedUrl::get(
        new SourceBackupStorage('https://s3.amazonaws.com', 'examplebucket', 'v1', 'v2', 'us-east-1'),
        'AKIAIOSFODNN7EXAMPLE',
        'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
        'test.txt',
        CarbonImmutable::parse('2013-05-24T00:00:00Z'),
        86400,
    );

    expect($url)->toBe('https://examplebucket.s3.amazonaws.com/test.txt?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Date=20130524T000000Z&X-Amz-Expires=86400&X-Amz-SignedHeaders=host&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404');
});

test('path-style endpoints (MinIO, self-hosted S3) keep the bucket in the path and the port', function (): void {
    $url = PresignedUrl::get(
        new SourceBackupStorage('http://minio.internal:9000', 'backups', 'v1', 'v2', null, pathStyle: true),
        'key', 'secret', 'dokploy/shop-db/2026-12-05.sql.gz', CarbonImmutable::parse('2026-12-05T10:00:00Z'), 3600,
    );

    expect($url)->toStartWith('http://minio.internal:9000/backups/dokploy/shop-db/2026-12-05.sql.gz?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=key%2F20261205%2Fus-east-1%2Fs3%2Faws4_request&')
        ->and($url)->toContain('X-Amz-Expires=3600')
        ->and($url)->not->toContain('secret');
});

test('an endpoint that isn’t http(s) or an expiry past seven days is refused', function (string $endpoint, int $seconds): void {
    expect(fn (): string => PresignedUrl::get(new SourceBackupStorage($endpoint, 'b', 'v1', 'v2'), 'k', 's', 'o', CarbonImmutable::now(), $seconds))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'ftp' => ['ftp://files.example.com', 60],
    'no host' => ['https://', 60],
    'too long' => ['https://s3.example.com', 604801],
]);
