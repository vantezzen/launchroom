<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\NeedsYouWait;
use Spatie\LaravelData\Data;

/**
 * What an import will do (docs/25 §3), computed by
 * App\Support\Imports\ImportPlanner from the inventory and the choices and
 * frozen on the run when it starts. Value-free by construction: it can be
 * stored as JSON and shown as it is.
 */
final class ImportPlan extends Data
{
    /**
     * @param  list<PlannedProject>  $projects
     * @param  list<PlannedService>  $services  every source service and database, imported or not
     * @param  list<PlannedDataItem>  $data
     * @param  list<PlannedVolumeItem>  $volumes
     * @param  list<PlannedDomainItem>  $domains
     * @param  list<InferredLink>  $links
     * @param  list<NeedsYouQuestion>  $questions
     * @param  list<string>  $warnings  the reader's, one sentence each
     * @param  list<PlannedEnvironment>  $environments  lasting non-production environments, created from production
     * @param  list<PlannedBucketItem>  $buckets  object storage copied with the projects (D144)
     */
    public function __construct(
        public array $projects = [],
        public array $services = [],
        public array $data = [],
        public array $volumes = [],
        public array $domains = [],
        public array $links = [],
        public array $questions = [],
        public array $warnings = [],
        public array $environments = [],
        public array $buckets = [],
    ) {}

    public function bucket(string $key): ?PlannedBucketItem
    {
        foreach ($this->buckets as $bucket) {
            if ($bucket->key === $key) {
                return $bucket;
            }
        }

        return null;
    }

    public function project(string $key): ?PlannedProject
    {
        foreach ($this->projects as $project) {
            if ($project->key === $key) {
                return $project;
            }
        }

        return null;
    }

    public function environment(string $key): ?PlannedEnvironment
    {
        foreach ($this->environments as $environment) {
            if ($environment->key === $key) {
                return $environment;
            }
        }

        return null;
    }

    public function dataItem(string $key): ?PlannedDataItem
    {
        foreach ($this->data as $item) {
            if ($item->key === $key) {
                return $item;
            }
        }

        return null;
    }

    public function question(string $id): ?NeedsYouQuestion
    {
        foreach ($this->questions as $question) {
            if ($question->id === $id) {
                return $question;
            }
        }

        return null;
    }

    /**
     * Questions still open that hold back $wait.
     *
     * @return list<NeedsYouQuestion>
     */
    public function open(NeedsYouWait $wait): array
    {
        return array_values(array_filter($this->questions, static fn (NeedsYouQuestion $question): bool => $question->wait === $wait && ! $question->isSettled()));
    }

    /** The run can start: something is imported and nothing that must be answered first is open. */
    public function canStart(): bool
    {
        return $this->projects !== [] && $this->open(NeedsYouWait::Start) === [];
    }

    public function expectedBytes(): int
    {
        return array_sum(array_map(static fn (PlannedDataItem $item): int => $item->expectedBytes ?? 0, $this->data));
    }
}
