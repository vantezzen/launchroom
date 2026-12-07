<?php

declare(strict_types=1);

namespace App\Drivers\StorageEngines;

use App\Data\Services\BucketSettings;
use App\Data\Services\BucketSource;
use App\Enums\StorageEngine;
use App\Support\Images\ImageReference;

/**
 * The typed registry of storage engine drivers (D144).
 */
final readonly class StorageEngines
{
    /**
     * @param  array<string, array<string, string>>  $images  engine => version => reference
     */
    public function __construct(
        private array $images,
    ) {}

    public static function fromConfig(): self
    {
        /** @var array<string, array<string, string>> $images */
        $images = array_map(
            static fn (mixed $engine): array => is_array($engine) && is_array($engine['images'] ?? null) ? array_filter($engine['images'], is_string(...)) : [],
            config()->array('launchroom.storage_engines'),
        );

        return new self($images);
    }

    public function for(StorageEngine $engine): StorageEngineDriver
    {
        return match ($engine) {
            StorageEngine::Versitygw => new Versitygw(array_map(strval(...), $this->images[$engine->value] ?? [])),
        };
    }

    public function image(BucketSource $source): ImageReference
    {
        return $this->for($source->engine)->image($source->version);
    }

    /**
     * A new Bucket service's source: the default engine at its newest version.
     *
     * @param  list<BucketSettings>  $buckets
     */
    public function source(array $buckets): BucketSource
    {
        return new BucketSource(StorageEngine::Versitygw, $this->for(StorageEngine::Versitygw)->defaultVersion(), $buckets);
    }
}
