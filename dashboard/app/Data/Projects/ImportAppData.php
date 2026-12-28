<?php

declare(strict_types=1);

namespace App\Data\Projects;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * An app of the repository to create as a service when importing.
 */
final class ImportAppData extends Data
{
    /**
     * @param  list<ImportProcessData>  $processes  workers and cron jobs that run this app's image
     * @param  list<ImportVariableData>  $variables  variables set on import, typed or pasted (U09a, D184; empty values skipped)
     * @param  list<string>|null  $startCommand  argv that replaces the detected start command
     * @param  list<string>  $externals  preset ids of outside services its `.env.example` names that become nodes it connects to (D162)
     */
    public function __construct(
        #[Min(1), Max(63)]
        public string $name,
        #[Max(1024), Regex('#^(?:'.Grammar::REL_PATH_BODY.')?$#D')]
        public ?string $rootDirectory = null,
        #[Between(1, 65535)]
        public ?int $port = null,
        /** Detected framework (display only; picks Laravel-style connection variables). */
        #[Max(40)]
        public ?string $framework = null,
        #[Max(6)]
        public array $processes = [],
        #[Max(100)]
        public array $variables = [],
        public array $externals = [],
        #[Max(4096)]
        public ?string $installCommand = null,
        #[Max(4096)]
        public ?string $buildCommand = null,
        public ?array $startCommand = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            // Without a rule of its own, a list of strings is `required`, which refuses the empty list of an app without any.
            'externals' => ['sometimes', 'array', 'max:12'],
            'externals.*' => ['string', 'max:40'],
            'startCommand' => ['nullable', 'array', 'list', 'min:1', 'max:256'],
            'startCommand.*' => ['string', 'max:4096'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'name' => $this->name,
            'rootDirectory' => $this->rootDirectory,
            'variables' => array_map(static fn (ImportVariableData $variable): string => $variable->key, $this->variables),
        ];
    }
}
