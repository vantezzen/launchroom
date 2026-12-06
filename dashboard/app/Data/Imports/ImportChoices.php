<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Data\Protocol\MapTransformer;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;

/**
 * What the user chose in the Choose and Review steps (docs/25 §6). Holds no
 * values: a pasted value is sealed into the run's vault first and answered
 * by its ref.
 */
final class ImportChoices extends Data
{
    /**
     * @param  list<string>  $projects  source project refs to import; empty with `everything` false imports nothing
     * @param  list<string>  $leaveOut  refs of services and databases left out
     * @param  list<string>  $importAgain  source project refs imported again although an earlier import created them
     * @param  array<string, string>  $names  plan project key => project name
     * @param  list<NeedsYouAnswer>  $answers
     */
    public function __construct(
        public bool $everything = true,
        public array $projects = [],
        public array $leaveOut = [],
        public array $importAgain = [],
        /** A JSON object even when empty: API clients (the CLI) read it as a map. */
        #[WithTransformer(MapTransformer::class)]
        public array $names = [],
        public array $answers = [],
    ) {}

    public function chooses(string $projectRef): bool
    {
        return $this->everything || in_array($projectRef, $this->projects, true);
    }

    public function answer(string $questionId): ?NeedsYouAnswer
    {
        foreach ($this->answers as $answer) {
            if ($answer->questionId === $questionId) {
                return $answer;
            }
        }

        return null;
    }
}
