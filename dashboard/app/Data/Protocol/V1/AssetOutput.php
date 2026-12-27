<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * BuildSummary `assets` (D171, docs/05 §4.5): the app's folder of hashed
 * files, which the edge can serve and keep across deployments. `root` is the
 * folder inside the image, `path` the URL path the app serves it at,
 * `version` the id in the build's asset URLs (`?dpl=`).
 */
final class AssetOutput extends Data
{
    /**
     * @param  array<string, string>|null  $headers  response headers the app sets on every file there
     */
    public function __construct(
        #[Max(1024), Regex(Grammar::CONTAINER_PATH)]
        public string $root,
        #[Max(128), Regex(Grammar::ROUTE_PATH_PREFIX)]
        public string $path,
        #[Max(128), Regex(Grammar::ASSET_VERSION)]
        public ?string $version = null,
        public ?array $headers = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return ['headers' => ['nullable', 'array', 'max:16'], 'headers.*' => ['string', 'max:1024']];
    }
}
