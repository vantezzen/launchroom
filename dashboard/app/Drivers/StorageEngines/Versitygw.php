<?php

declare(strict_types=1);

namespace App\Drivers\StorageEngines;

use App\Data\Services\HealthcheckSettings;
use App\Drivers\DatabaseEngines\DriverVariable;
use App\Enums\StorageEngine;
use App\Enums\VariableType;
use App\Support\Images\ImageReference;
use InvalidArgumentException;

/**
 * versitygw with its posix backend (D144): every object is a plain file
 * under /data/<bucket>/<key>, so volume backups, exports and SFTP into the
 * volume work unchanged. It runs as root inside its container and needs no
 * capability beyond cap-drop ALL: the volume is its own.
 */
final readonly class Versitygw implements StorageEngineDriver
{
    public const int PORT = 7070;

    public const string REGION = 'us-east-1';

    /**
     * @param  array<string, string>  $images  version => digest-pinned reference
     */
    public function __construct(
        private array $images,
    ) {}

    public function engine(): StorageEngine
    {
        return StorageEngine::Versitygw;
    }

    public function versions(): array
    {
        return array_map(strval(...), array_keys($this->images));
    }

    public function defaultVersion(): string
    {
        return $this->versions()[0] ?? throw new InvalidArgumentException('No version is configured for versitygw.');
    }

    public function image(string $version): ImageReference
    {
        $image = ImageReference::tryParse($this->images[$version] ?? '');

        if (! $image instanceof ImageReference || ! $image->isPinned()) {
            throw new InvalidArgumentException("No digest-pinned image is configured for versitygw {$version}.");
        }

        return $image;
    }

    public function port(): int
    {
        return self::PORT;
    }

    public function region(): string
    {
        return self::REGION;
    }

    public function volumeMountPath(): string
    {
        return '/data';
    }

    public function args(): array
    {
        return ['posix', '/data'];
    }

    public function accessKeyEnv(): string
    {
        return 'ROOT_ACCESS_KEY';
    }

    public function secretKeyEnv(): string
    {
        return 'ROOT_SECRET_KEY';
    }

    public function variables(): array
    {
        return [
            new DriverVariable('ROOT_ACCESS_KEY', '${{ secret(20) }}', VariableType::Secret),
            new DriverVariable('ROOT_SECRET_KEY', '${{ secret(40) }}', VariableType::Secret),
            new DriverVariable('S3_ENDPOINT', 'http://${{PRIVATE_HOST}}:'.self::PORT),
            new DriverVariable('S3_REGION', self::REGION),
            new DriverVariable('S3_ACCESS_KEY_ID', '${{ROOT_ACCESS_KEY}}'),
            new DriverVariable('S3_SECRET_ACCESS_KEY', '${{ROOT_SECRET_KEY}}'),
            new DriverVariable('S3_FORCE_PATH_STYLE', 'true'),
        ];
    }

    public function connectionVariables(string $slug): array
    {
        return [
            'S3_ENDPOINT' => "\${{{$slug}.S3_ENDPOINT}}",
            'S3_REGION' => "\${{{$slug}.S3_REGION}}",
            'S3_BUCKET' => "\${{{$slug}.S3_BUCKET}}",
            'S3_ACCESS_KEY_ID' => "\${{{$slug}.S3_ACCESS_KEY_ID}}",
            'S3_SECRET_ACCESS_KEY' => "\${{{$slug}.S3_SECRET_ACCESS_KEY}}",
            'S3_FORCE_PATH_STYLE' => 'true',
            // The names the AWS SDKs read by themselves.
            'AWS_ENDPOINT_URL_S3' => "\${{{$slug}.S3_ENDPOINT}}",
            'AWS_REGION' => "\${{{$slug}.S3_REGION}}",
            'AWS_ACCESS_KEY_ID' => "\${{{$slug}.S3_ACCESS_KEY_ID}}",
            'AWS_SECRET_ACCESS_KEY' => "\${{{$slug}.S3_SECRET_ACCESS_KEY}}",
        ];
    }

    public function health(): HealthcheckSettings
    {
        return HealthcheckSettings::tcp(startPeriodSeconds: 30, intervalSeconds: 10, failureThreshold: 5);
    }

    public function capabilities(): array
    {
        return [];
    }
}
