<?php

declare(strict_types=1);

namespace App\Data\Imports\Inputs;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * PUT imports/{importRun}/choices: what to import (docs/25 §6.3 Choose,
 * Review). The plan is recomputed from it; answers are separate
 * (POST imports/{importRun}/answers) and kept.
 */
final class SaveImportChoicesData extends Data
{
    /**
     * @param  list<string>|null  $projects  source project refs (with `everything` false)
     * @param  list<string>|null  $leaveOut  refs of services, databases and environments left out
     * @param  list<string>|null  $importAgain  source project refs imported again
     * @param  array<string, string>|null  $names  plan project key => project name
     */
    public function __construct(
        public bool $everything = true,
        #[Max(500)]
        public ?array $projects = null,
        #[Max(2000)]
        public ?array $leaveOut = null,
        #[Max(500)]
        public ?array $importAgain = null,
        #[Max(500)]
        public ?array $names = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'projects.*' => ['string', 'max:255'],
            'leaveOut.*' => ['string', 'max:255'],
            'importAgain.*' => ['string', 'max:255'],
            'names.*' => ['string', 'min:1', 'max:100'],
        ];
    }
}
