<?php

declare(strict_types=1);

namespace App\Data\Services;

use App\Enums\ServiceSourceType;
use App\Enums\StorageEngine;
use App\Exceptions\DomainRuleViolation;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * A Bucket service (D144): S3-compatible storage on the service's own
 * volume, served by a storage engine at a version, with the buckets
 * launchroomd creates once it runs. The buckets are part of the source, so
 * every environment gets the same names (each with its own files) and a
 * change is staged like any other.
 */
final class BucketSource extends Data implements ServiceSource
{
    /** At most this many buckets per service (protocol BucketsSpec). */
    public const int MAX_BUCKETS = 16;

    /**
     * @param  list<BucketSettings>  $buckets
     */
    public function __construct(
        public StorageEngine $engine,
        #[Regex(DatabaseSource::VERSION)]
        public string $version,
        #[DataCollectionOf(BucketSettings::class)]
        public array $buckets = [],
    ) {}

    /** `S3 storage (versitygw 1.9)`. */
    public function label(): string
    {
        return 'S3 storage ('.$this->engine->label().' '.$this->version.')';
    }

    /** The bucket apps use when they name none (`S3_BUCKET`). */
    public function defaultBucket(): ?string
    {
        return $this->buckets[0]->name ?? null;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(static fn (BucketSettings $bucket): string => $bucket->name, $this->buckets);
    }

    /**
     * At least one bucket, at most MAX_BUCKETS, each name once: launchroomd
     * creates them all (protocol BucketsSpec).
     *
     * @throws DomainRuleViolation
     */
    public function assertUsable(): void
    {
        $names = $this->names();

        if ($names === []) {
            throw DomainRuleViolation::on('buckets', 'Add at least one bucket.');
        }

        if (count($names) > self::MAX_BUCKETS) {
            throw DomainRuleViolation::on('buckets', 'A Bucket service holds at most '.self::MAX_BUCKETS.' buckets.');
        }

        if (count(array_unique($names)) !== count($names)) {
            throw DomainRuleViolation::on('buckets', 'Each bucket needs its own name.');
        }
    }

    public function bucket(string $name): ?BucketSettings
    {
        foreach ($this->buckets as $bucket) {
            if ($bucket->name === $name) {
                return $bucket;
            }
        }

        return null;
    }

    public function type(): ServiceSourceType
    {
        return ServiceSourceType::Bucket;
    }
}
