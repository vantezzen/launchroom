<?php

declare(strict_types=1);

namespace App\Data\Projects;

use App\Support\Services\VolumeMountRules;
use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * "Deploy an image" (`POST /projects/image`, U04): a new project with one
 * image service, its variables, folders and databases, deployed right away
 * unless `deploy` is false. Without a port the service runs in the
 * background (no address).
 */
final class ImportImageData extends Data
{
    /**
     * @param  list<string>|null  $startCommand  argv that replaces the image's command
     * @param  list<ImportVariableData>  $variables  redacted like the ones of ImportAppData
     * @param  list<ImportDatabaseData>  $databases  connected to the image service (`connectTo` is ignored)
     * @param  list<string>  $folders  mount paths whose files outlive a deploy
     */
    public function __construct(
        #[Min(1), Max(100)]
        public string $name,
        #[Min(1), Max(512)]
        public string $image,
        #[Min(1), Max(63)]
        public string $serviceName,
        #[Between(1, 65535)]
        public ?int $port = null,
        public bool $deploy = true,
        public ?array $startCommand = null,
        #[Max(100)]
        public array $variables = [],
        #[Max(6)]
        public array $databases = [],
        public array $folders = [],
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'startCommand' => ['nullable', 'array', 'list', 'min:1', 'max:256'],
            'startCommand.*' => ['string', 'max:4096'],
            'folders' => ['sometimes', 'array', 'list', 'max:8'],
            'folders.*' => ['string', 'distinct', 'max:'.VolumeMountRules::MAX_LENGTH, 'regex:'.VolumeMountRules::PATH],
        ];
    }
}
