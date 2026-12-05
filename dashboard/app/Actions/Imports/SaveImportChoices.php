<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Data\Imports\ImportChoices;
use App\Data\Imports\Inputs\SaveImportChoicesData;
use App\Enums\Imports\ImportRunStatus;
use App\Events\Broadcasts\ImportChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\Imports\ImportRun;
use App\Services\Imports\ImportPlans;
use Illuminate\Support\Facades\DB;

/**
 * Stores what the user chose in Choose and Review (docs/25 §6.3) and
 * computes the plan again, so the page always shows the real result.
 * Answers given so far are kept.
 */
final readonly class SaveImportChoices
{
    public function __construct(
        private ImportPlans $plans,
    ) {}

    public function handle(ImportRun $run, SaveImportChoicesData $data): ImportRun
    {
        return DB::transaction(function () use ($run, $data): ImportRun {
            $locked = ImportRun::query()->whereKey($run->id)->with('source')->lockForUpdate()->firstOrFail();

            if ($locked->status !== ImportRunStatus::Planning) {
                throw DomainRuleViolation::conflict('This import has started; its choices are fixed.');
            }

            $choices = new ImportChoices(
                everything: $data->everything,
                projects: $this->strings($data->projects ?? []),
                leaveOut: $this->strings($data->leaveOut ?? []),
                importAgain: $this->strings($data->importAgain ?? []),
                names: array_filter(array_map(trim(...), $data->names ?? []), static fn (string $name): bool => $name !== ''),
                answers: $locked->choices->answers,
            );

            $locked->choices = $choices;
            $locked->plan = $this->plans->plan($locked, $choices)->plan;
            $locked->save();
            ImportChanged::about($locked);

            return $locked;
        });
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private function strings(array $values): array
    {
        return array_values(array_unique(array_filter($values, is_string(...))));
    }
}
