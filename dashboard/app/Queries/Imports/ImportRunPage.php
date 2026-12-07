<?php

declare(strict_types=1);

namespace App\Queries\Imports;

use App\Actions\Imports\SkipImportItem;
use App\Data\Imports\ImportPlan;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\Pages\ImportDoneData;
use App\Data\Imports\Pages\ImportDoneRowData;
use App\Data\Imports\Pages\ImportRunItemData;
use App\Data\Imports\Pages\ImportRunPageData;
use App\Data\Imports\Pages\ImportRunProgressData;
use App\Data\Imports\Pages\ImportRunProjectData;
use App\Data\Imports\Pages\ImportUrlColumnData;
use App\Data\Imports\Pages\ImportUrlMapData;
use App\Data\Imports\PlannedBucketItem;
use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\PlannedEnvironment;
use App\Data\Imports\PlannedService;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\NeedsYouWait;
use App\Enums\Imports\PlannedServiceStatus;
use App\Enums\Imports\SourceBucketKind;
use App\Enums\StatusTone;
use App\Models\Domain;
use App\Models\Environment;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Support\Imports\BucketUrls;
use App\Support\Imports\SourceGuide;
use App\Support\Links;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Props of `imports/run` (docs/25 §6, §8.1): the hero numbers, one block
 * per launchroom project with its environments, data, volumes and
 * domains, the questions the run waits on, and once it ended the done
 * summary. Item labels come from the frozen plan; created rows link to
 * where they live.
 */
final readonly class ImportRunPage
{
    public function __construct(
        private ImportRunHeader $header,
        private ImportServers $servers,
        private ImportCopyProgress $progress,
    ) {}

    public function for(ImportRun $run, User $user): ImportRunPageData
    {
        $plan = $run->plan ?? new ImportPlan;
        $items = ImportRunItem::query()->where('import_run_id', $run->id)->orderBy('position')->get();
        $canUpdate = Gate::forUser($user)->allows('update', $run);
        $live = $this->liveBytes($items);
        $links = $this->links($items);
        $projects = [];

        foreach ($items->groupBy('project_key') as $key => $group) {
            $project = $group->firstWhere('key', $key);

            if (! $project instanceof ImportRunItem) {
                continue;
            }

            $row = fn (ImportRunItem $item): ImportRunItemData => $this->item($run, $plan, $item, $canUpdate, $live, $links);
            $projects[] = new ImportRunProjectData(
                key: (string) $key,
                name: $plan->project((string) $key)->name ?? (string) $key,
                projectId: $links['projects'][$project->project_id ?? 0]['id'] ?? null,
                href: $links['projects'][$project->project_id ?? 0]['href'] ?? null,
                project: $row($project),
                environments: array_values($group->filter(static fn (ImportRunItem $item): bool => $item->kind === ImportItemKind::Project && $item->key !== $key)->map($row)->all()),
                databases: array_values($group->filter(static fn (ImportRunItem $item): bool => $item->kind === ImportItemKind::Database)->map($row)->all()),
                volumes: array_values($group->filter(static fn (ImportRunItem $item): bool => $item->kind === ImportItemKind::Volume)->map($row)->all()),
                domains: array_values($group->filter(static fn (ImportRunItem $item): bool => $item->kind === ImportItemKind::Domain)->map($row)->all()),
                buckets: array_values($group->filter(static fn (ImportRunItem $item): bool => $item->kind === ImportItemKind::Bucket)->map($row)->all()),
            );
        }

        return new ImportRunPageData(
            run: $this->header->for($run, $user),
            progress: new ImportRunProgressData(
                projectsTotal: $run->projects_total,
                projectsReady: $run->projects_ready,
                bytesExpected: $run->bytes_expected,
                bytesCopied: max($run->bytes_copied, array_sum($live)),
                issues: $items->filter(static fn (ImportRunItem $item): bool => in_array($item->status, [ImportItemStatus::Failed, ImportItemStatus::Skipped], true))->count(),
                resumedAt: $run->resumed_from?->toIso8601ZuluString(),
            ),
            projects: $projects,
            questions: $this->questions($plan, $items),
            servers: $run->status->isAdvancing() ? $this->servers->for(Team::query()->findOrFail($run->team_id)) : [],
            done: $run->status->isOpen() ? null : $this->done($run, $plan, $items),
        );
    }

    /**
     * Open questions the run waits on: the plan's that hold back a deploy
     * or a copy, and the ones an item raised while it ran.
     *
     * @param  Collection<int, ImportRunItem>  $items
     * @return list<NeedsYouQuestion>
     */
    private function questions(ImportPlan $plan, Collection $items): array
    {
        $waitedOn = $items->filter(static fn (ImportRunItem $item): bool => $item->status === ImportItemStatus::Waiting)->map(static fn (ImportRunItem $item): ?string => $item->state->question)->filter()->all();

        return array_values(array_filter($plan->questions, static fn (NeedsYouQuestion $question): bool => in_array($question->id, $waitedOn, true)
            || (! $question->isSettled() && $question->wait !== NeedsYouWait::Start)));
    }

    /**
     * @param  array<int, int>  $live
     * @param  array{projects: array<int, array{id: string, href: string}>, environments: array<int, string>, services: array<int, string>}  $links
     */
    private function item(ImportRun $run, ImportPlan $plan, ImportRunItem $item, bool $canUpdate, array $live, array $links): ImportRunItemData
    {
        [$label, $detail, $href] = $this->describe($plan, $item, $links);
        $open = $run->status->isAdvancing() || $run->status === ImportRunStatus::FinishedWithIssues;
        $data = $item->kind === ImportItemKind::Database ? $plan->dataItem($item->key) : null;
        $choice = $data?->question === null ? null : $plan->question($data->question)?->choice();
        $copiedFromSource = $data instanceof PlannedDataItem && in_array($data->path, [DataPath::SameHost, DataPath::Url, DataPath::BackupFile], true) && ! in_array($choice, [NeedsYouChoice::Upload, NeedsYouChoice::StartEmpty], true);

        return new ImportRunItemData(
            id: $item->public_id,
            kind: $item->kind,
            key: $item->key,
            label: $label,
            detail: $detail,
            step: $item->step,
            steps: $item->kind->steps(),
            status: $item->status,
            failedStep: $item->failed_step === null ? null : ImportItemStep::tryFrom($item->failed_step),
            message: $item->message,
            expectedBytes: $item->expected_bytes,
            copiedBytes: $item->daemon_task_id !== null ? ($live[$item->daemon_task_id] ?? $item->copied_bytes) : $item->copied_bytes,
            attempts: $item->attempts,
            startedAt: $item->started_at?->toIso8601ZuluString(),
            finishedAt: $item->finished_at?->toIso8601ZuluString(),
            href: $href,
            question: $item->status === ImportItemStatus::Waiting ? $item->state->question : null,
            resumeAt: $item->resume_at?->toIso8601ZuluString(),
            canRetry: $canUpdate && $open && $item->status === ImportItemStatus::Failed && $run->purged_at === null,
            // Offered where the run stopped on the row (docs/25 §6.2), not on every row still to come.
            canSkip: $canUpdate && $open && in_array($item->status, [ImportItemStatus::Failed, ImportItemStatus::Waiting], true) && $item->status->canTransitionTo(ImportItemStatus::Skipped),
            skipWarning: $item->kind === ImportItemKind::Database ? SkipImportItem::DATABASE_WARNING : null,
            canCopyLatest: $canUpdate && $copiedFromSource && $item->status === ImportItemStatus::Done && ! $item->state->copyAgain && $run->purged_at === null,
            canUpload: $canUpdate && $open && $data instanceof PlannedDataItem && ($data->path === DataPath::Upload || $choice === NeedsYouChoice::Upload)
                && $item->status === ImportItemStatus::Waiting && $item->state->transferId === null && $item->state->waitingSince !== null,
        );
    }

    /**
     * @param  array{projects: array<int, array{id: string, href: string}>, environments: array<int, string>, services: array<int, string>}  $links
     * @return array{string, string|null, string|null}
     */
    private function describe(ImportPlan $plan, ImportRunItem $item, array $links): array
    {
        $project = $plan->project($item->project_key);
        $serviceName = static function (string $key) use ($project): string {
            foreach ($project->blueprint->services ?? [] as $service) {
                if ($service->key === $key) {
                    return $service->name;
                }
            }

            return $key;
        };

        return match ($item->kind) {
            ImportItemKind::Project => ($environment = $plan->environment($item->key)) instanceof PlannedEnvironment
                ? [$environment->name, 'Environment created from production', $links['environments'][$item->state->environmentId ?? 0] ?? null]
                : [$project->name ?? $item->key, null, $links['environments'][$item->state->environmentId ?? 0] ?? null],
            ImportItemKind::Database => ($data = $plan->dataItem($item->key)) instanceof PlannedDataItem
                ? [$serviceName($data->service).($data->targetDatabase !== null ? " → {$data->targetDatabase}" : '').($data->environment !== null ? ' in '.($plan->environment($data->environment)->name ?? 'another environment') : ''), $this->sourceName($plan, $data->source), null]
                : [$item->key, null, null],
            ImportItemKind::Volume => $this->volume($plan, $item, $serviceName),
            ImportItemKind::Domain => [substr($item->key, strlen('domain:')), $item->service_id === null ? null : ($links['services'][$item->service_id] ?? null), null],
            ImportItemKind::Bucket => ($bucket = $plan->bucket($item->key)) instanceof PlannedBucketItem
                ? [$bucket->name, 'Into '.$serviceName($bucket->service).($bucket->targetBucket !== $bucket->name ? " → {$bucket->targetBucket}" : ''), null]
                : [$item->key, null, null],
        };
    }

    /**
     * @param  callable(string): string  $serviceName
     * @return array{string, string|null, string|null}
     */
    private function volume(ImportPlan $plan, ImportRunItem $item, callable $serviceName): array
    {
        foreach ($plan->volumes as $volume) {
            if ($volume->key === $item->key) {
                return [$volume->mountPath, $serviceName($volume->service), null];
            }
        }

        return [$item->key, null, null];
    }

    private function sourceName(ImportPlan $plan, string $ref): ?string
    {
        $found = array_find($plan->services, static fn (PlannedService $service): bool => $service->ref === $ref);

        return $found?->name;
    }

    /**
     * @param  Collection<int, ImportRunItem>  $items
     */
    private function done(ImportRun $run, ImportPlan $plan, Collection $items): ImportDoneData
    {
        $rows = [];
        $links = $this->links($items);

        foreach ($items as $item) {
            [$label] = $this->describe($plan, $item, $links);
            $row = match ($item->status) {
                ImportItemStatus::Failed => new ImportDoneRowData(StatusTone::Failed, "{$label} failed", $item->message, null),
                ImportItemStatus::Skipped => new ImportDoneRowData(StatusTone::Warning, "{$label} was skipped", $item->message, null),
                ImportItemStatus::Cancelled => new ImportDoneRowData(StatusTone::Idle, "{$label} was cancelled", null, null),
                ImportItemStatus::Done => $item->kind === ImportItemKind::Project
                    ? new ImportDoneRowData(StatusTone::Active, "{$label} runs here", null, $links['projects'][$item->project_id ?? 0]['href'] ?? null)
                    : null,
                default => null,
            };

            if ($row instanceof ImportDoneRowData) {
                $rows[] = $row;
            }
        }

        $toSwitch = $items->filter(static fn (ImportRunItem $item): bool => $item->kind === ImportItemKind::Domain && $item->status === ImportItemStatus::Done && $item->step !== ImportItemStep::Live)->count();

        if ($toSwitch > 0) {
            $rows[] = new ImportDoneRowData(StatusTone::Staged, $toSwitch === 1 ? 'Switch 1 domain' : "Switch {$toSwitch} domains", 'The old platform serves them until their DNS points here.', route('imports.cutover', $run));
        }

        usort($rows, static fn (ImportDoneRowData $a, ImportDoneRowData $b): int => $b->tone->rank() <=> $a->tone->rank());
        $tone = $rows === [] ? StatusTone::Idle : $rows[0]->tone;
        $kind = ImportSourceKind::from($run->source_kind);
        $source = $run->source;

        return new ImportDoneData(
            tone: $tone === StatusTone::Staged ? StatusTone::Active : $tone,
            title: match ($run->status) {
                ImportRunStatus::Cancelled => 'Import cancelled',
                ImportRunStatus::FinishedWithIssues => 'Imported with issues',
                default => $run->projects_ready === 1 ? 'Imported 1 project' : "Imported {$run->projects_ready} projects",
            },
            rows: $rows,
            staysAtSource: array_values(array_map(
                static fn (PlannedService $service): string => "{$service->name} stays on {$kind->label()}".($service->reason !== null ? ': '.rtrim($service->reason, '.').'.' : '.'),
                array_filter($plan->services, static fn (PlannedService $service): bool => $service->status === PlannedServiceStatus::CantImport),
            )),
            domainsToSwitch: $toSwitch,
            tokenDeleted: $source === null || ! $source->hasToken(),
            revokeHint: SourceGuide::revokeHint($kind),
            urlMap: $this->urlMap($plan, $items),
        );
    }

    /**
     * Copied buckets: their old and new URL prefixes, and the columns of
     * the imported database that still link to the old place (D144).
     *
     * @param  Collection<int, ImportRunItem>  $items
     * @return list<ImportUrlMapData>
     */
    private function urlMap(ImportPlan $plan, Collection $items): array
    {
        $map = [];

        foreach ($items->where('kind', ImportItemKind::Bucket) as $item) {
            $bucket = $plan->bucket($item->key);
            $project = $items->firstWhere('key', $item->project_key);

            if (! $bucket instanceof PlannedBucketItem || $item->status !== ImportItemStatus::Done || ! $project instanceof ImportRunItem) {
                continue;
            }

            $host = $bucket->publicVia === null ? null : $this->hostname($project, $bucket->publicVia);
            $to = match (true) {
                $host === null => null,
                $bucket->kind === SourceBucketKind::Supabase => "https://{$host}/storage/v1/object/public/{$bucket->targetBucket}/",
                default => "https://{$host}/{$bucket->targetBucket}/",
            };
            $public = $bucket->kind === SourceBucketKind::Supabase || $bucket->public;

            $map[] = new ImportUrlMapData(
                bucket: $bucket->name,
                from: BucketUrls::oldPrefixes($bucket),
                to: $public ? $to : null,
                hint: match (true) {
                    $to === null => 'Add a domain to '.($bucket->publicVia ?? 'the service').' to serve these files by URL.',
                    ! $public => "Turn on public files for {$bucket->targetBucket} in its settings to serve them by URL.",
                    default => null,
                },
                columns: array_map(static fn (array $column): ImportUrlColumnData => new ImportUrlColumnData($column['table'], $column['column'], $column['rows'], $column['capped']), $item->state->urlColumns ?? []),
                scanned: $item->state->urlColumns !== null,
            );
        }

        return $map;
    }

    /** The first domain of the service with blueprint key $key in the project's environment. */
    private function hostname(ImportRunItem $project, string $key): ?string
    {
        $serviceId = $project->state->services[$key] ?? null;
        $instance = $serviceId === null || $project->state->environmentId === null ? null : ServiceInstance::query()
            ->where('environment_id', $project->state->environmentId)
            ->where('service_id', $serviceId)
            ->first();

        $hostname = $instance === null ? null : Domain::query()->where('service_instance_id', $instance->id)->orderBy('id')->value('hostname');

        return is_string($hostname) ? $hostname : null;
    }

    /**
     * Bytes the running copies moved so far, by task id.
     *
     * @param  Collection<int, ImportRunItem>  $items
     * @return array<int, int>
     */
    private function liveBytes(Collection $items): array
    {
        $tasks = array_values($items->filter(static fn (ImportRunItem $item): bool => $item->daemon_task_id !== null && $item->state->task === 'import')->map(static fn (ImportRunItem $item): int => (int) $item->daemon_task_id)->all());

        return $this->progress->bytes($tasks);
    }

    /**
     * Where the created rows live, read once per page.
     *
     * @param  Collection<int, ImportRunItem>  $items
     * @return array{projects: array<int, array{id: string, href: string}>, environments: array<int, string>, services: array<int, string>}
     */
    private function links(Collection $items): array
    {
        $projects = Project::query()->whereKey($items->pluck('project_id')->filter()->unique()->values()->all())->get();
        $environments = Environment::query()->whereKey($items->map(static fn (ImportRunItem $item): ?int => $item->state->environmentId)->filter()->unique()->values()->all())->with('project')->get();
        $services = Service::query()->whereKey($items->pluck('service_id')->filter()->unique()->values()->all())->get();

        return [
            'projects' => $projects->mapWithKeys(static fn (Project $project): array => [$project->id => ['id' => $project->public_id, 'href' => Links::project($project)]])->all(),
            'environments' => $environments->mapWithKeys(static fn (Environment $environment): array => [$environment->id => Links::environment($environment)])->all(),
            'services' => $services->mapWithKeys(static fn (Service $service): array => [$service->id => $service->name])->all(),
        ];
    }
}
