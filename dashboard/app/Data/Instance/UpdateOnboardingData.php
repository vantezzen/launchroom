<?php

declare(strict_types=1);

namespace App\Data\Instance;

use App\Enums\Instance\OnboardingStep;
use Illuminate\Validation\Rule;
use Spatie\LaravelData\Data;

/**
 * Get started checklist: dismiss or reopen it, skip or un-skip a step,
 * leave updates manual.
 */
final class UpdateOnboardingData extends Data
{
    public function __construct(
        public ?bool $dismissed = null,
        public ?string $skip = null,
        public ?string $unskip = null,
        /** Go on without automatic updates (the instance owner's checklist only). */
        public ?bool $manualUpdates = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'skip' => ['nullable', 'string', Rule::in(OnboardingStep::skippableValues())],
            'unskip' => ['nullable', 'string', Rule::in(OnboardingStep::skippableValues())],
        ];
    }
}
