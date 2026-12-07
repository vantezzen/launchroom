<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Contracts\Git\SourceRepository;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\ImportServerData;
use App\Data\Imports\Inputs\AnswerImportQuestionData;
use App\Data\Imports\NeedsYouAnswer;
use App\Data\Imports\NeedsYouQuestion;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\NeedsYouType;
use App\Events\Broadcasts\ImportChanged;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Imports\AdvanceImportRunsJob;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Team;
use App\Queries\Imports\ImportServers;
use App\Services\Git\GitProviders;
use App\Services\Imports\ImportPlans;
use App\Services\Imports\ImportRepositoryFiles;
use App\Services\Imports\ImportSourceRecheck;
use App\Services\Imports\ImportVault;
use App\Support\Cron\CronGrammar;
use App\Support\Imports\DumpLink;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Answers one Needs-you question (docs/25 §5), in planning (the plan is
 * computed again) or while the run waits (the frozen plan records it and
 * the engine moves on). A pasted value is sealed into the run's vault and
 * the answer keeps only its ref.
 */
final readonly class AnswerImportQuestion
{
    public function __construct(
        private ImportVault $vault,
        private ImportPlans $plans,
        private ImportServers $servers,
        private GitProviders $repositories,
        private ImportSourceRecheck $recheck,
        private ImportRepositoryFiles $repositoryFiles,
    ) {}

    public function handle(ImportRun $run, AnswerImportQuestionData $data): ImportRun
    {
        // "Check again" reads the source once more first (outside the lock):
        // the database was opened there after launchroom read it.
        $question = $run->plan?->question($data->questionId);

        if ($question?->type === NeedsYouType::ReachDatabase && $data->choice === NeedsYouChoice::CheckAgain
            && ! $this->recheck->database($run->loadMissing('source'), $question->subject, $this->copyServerIps($run, $question))) {
            throw DomainRuleViolation::on('choice', 'launchroom read '.ImportSourceKind::from($run->source_kind)->label().' again and the database still isn’t reachable from outside. Open it there, then check again.');
        }

        // A picked repository: its Procfile or render.yaml goes into the inventory first (outside the lock: it reads git).
        if ($question?->type === NeedsYouType::PickRepository && $data->choice === NeedsYouChoice::PickRepository && $data->repositoryId !== null) {
            $this->repositoryFiles->afterPick($run, $question->subject, $data->repositoryId);
        }

        return DB::transaction(function () use ($run, $data): ImportRun {
            $locked = ImportRun::query()->whereKey($run->id)->with('source')->lockForUpdate()->firstOrFail();
            $planning = $locked->status === ImportRunStatus::Planning;

            if (! $planning && ! $locked->status->isAdvancing()) {
                throw DomainRuleViolation::conflict('This import has ended; nothing waits for an answer.');
            }

            $question = $locked->plan?->question($data->questionId)
                ?? throw DomainRuleViolation::on('questionId', 'This question isn’t open anymore. Reload the page.');

            if (! in_array($data->choice, $question->choices, true)) {
                throw DomainRuleViolation::on('choice', 'Pick one of the offered answers.');
            }

            $answer = $this->answer($locked, $question, $data);
            $answers = array_values(array_filter($locked->choices->answers, static fn (NeedsYouAnswer $given): bool => $given->questionId !== $question->id));
            $answers[] = $answer;
            $choices = $locked->choices;
            $locked->choices = new ImportChoices($choices->everything, $choices->projects, $choices->leaveOut, $choices->importAgain, $choices->names, $answers);

            if ($planning) {
                $locked->plan = $this->plans->plan($locked, $locked->choices)->plan;
                $locked->save();
                ImportChanged::about($locked);

                return $locked;
            }

            // Running: the frozen plan records the answer; the engine reads it.
            $plan = clone $locked->plan;

            foreach ($plan->questions as $open) {
                if ($open->id === $question->id) {
                    $open->answer = $answer;
                }
            }

            $locked->plan = $plan;

            $locked->save();
            $this->retryWaitingOn($locked, $question);
            ImportChanged::about($locked);
            dispatch(new AdvanceImportRunsJob($locked->id));

            return $locked;
        });
    }

    private function answer(ImportRun $run, NeedsYouQuestion $question, AnswerImportQuestionData $data): NeedsYouAnswer
    {
        return match ($data->choice) {
            NeedsYouChoice::ProvideValue => new NeedsYouAnswer($question->id, $data->choice, valueRef: $this->seal($run, $data->value)),
            NeedsYouChoice::BackupLink => new NeedsYouAnswer($question->id, $data->choice, valueRef: $this->seal($run, $this->dumpLink($data->value))),
            NeedsYouChoice::ProvideKeys => new NeedsYouAnswer($question->id, $data->choice, valueRef: $this->seal($run, $this->keys($data->text, $data->value))),
            NeedsYouChoice::Rename => new NeedsYouAnswer($question->id, $data->choice, text: $this->name($data->text)),
            NeedsYouChoice::SetSchedule => new NeedsYouAnswer($question->id, $data->choice, text: $this->cron($data->text)),
            NeedsYouChoice::UseServer => new NeedsYouAnswer($question->id, $data->choice, serverId: $this->server($run, $data->serverId)),
            NeedsYouChoice::PickRepository => new NeedsYouAnswer($question->id, $data->choice, repositoryId: $this->repository($run, $data->repositoryId)),
            NeedsYouChoice::CopyFromServer => new NeedsYouAnswer($question->id, $data->choice, text: $this->volumeName($question, $data->text)),
            default => new NeedsYouAnswer($question->id, $data->choice),
        };
    }

    private function seal(ImportRun $run, ?string $value): string
    {
        if ($value === null || $value === '') {
            throw DomainRuleViolation::on('value', 'Paste the value, or leave the variable empty.');
        }

        $values = $this->vault->values($run);
        $ref = $values->seal($value);
        $this->vault->storeValues($run, $values);

        return $ref;
    }

    /**
     * An S3 access key and its secret (bucket_keys, D144), sealed together.
     */
    private function keys(?string $id, #[SensitiveParameter] ?string $secret): string
    {
        $id = trim((string) $id);
        $secret = trim((string) $secret);

        if (preg_match('/^[A-Za-z0-9+\/=_.-]{8,256}$/D', $id) !== 1) {
            throw DomainRuleViolation::on('text', 'Paste the access key ID: 8 to 256 letters, digits and + / = _ . -');
        }

        if ($secret === '' || strlen($secret) > 1024 || preg_match('/[\x00-\x20\x7f]/', $secret) === 1) {
            throw DomainRuleViolation::on('value', 'Paste the secret access key that belongs to it.');
        }

        return json_encode(['id' => $id, 'secret' => $secret], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * A same-server volume copy (D142) is confirmed by typing the volume's
     * name: launchroom reads another platform's volume.
     */
    private function volumeName(NeedsYouQuestion $question, ?string $text): string
    {
        $volume = $question->volume;

        if ($volume === null || $text === null || ! hash_equals($volume, trim($text))) {
            throw DomainRuleViolation::on('text', 'Type '.($volume ?? 'the volume’s name').' to copy it from the server.');
        }

        return $volume;
    }

    private function name(?string $text): string
    {
        $name = trim((string) $text);

        if ($name === '' || mb_strlen($name) > 100) {
            throw DomainRuleViolation::on('text', 'A project name has 1 to 100 characters.');
        }

        return $name;
    }

    private function dumpLink(#[SensitiveParameter] ?string $value): string
    {
        $link = trim((string) $value);
        $error = $link === '' ? 'Paste the link to the dump.' : DumpLink::error($link, config()->boolean('launchroom.imports.plain_http_links'));

        if ($error !== null) {
            throw DomainRuleViolation::on('value', $error);
        }

        return $link;
    }

    private function cron(?string $text): string
    {
        $cron = trim((string) $text);
        $error = $cron === '' ? 'Enter a schedule like 0 3 * * *.' : CronGrammar::error($cron);

        if ($error !== null) {
            throw DomainRuleViolation::on('text', $error);
        }

        return CronGrammar::expand($cron);
    }

    /**
     * The public addresses of the servers a copy for $question's project may
     * run on (the picked one, else every server that runs apps): a source's
     * IP allow list has to let them in.
     *
     * @return list<string>
     */
    private function copyServerIps(ImportRun $run, NeedsYouQuestion $question): array
    {
        $chosen = $question->project === null ? null : $run->choices->answer(NeedsYouType::ChooseServer->value.':'.$question->project)?->serverId;

        return array_values(array_filter(array_map(
            static fn (ImportServerData $server): ?string => $chosen === null || $server->id === $chosen ? $server->publicIp : null,
            $this->servers->for(Team::query()->findOrFail($run->team_id)),
        ), is_string(...)));
    }

    private function server(ImportRun $run, ?string $serverId): string
    {
        $servers = $this->servers->for(Team::query()->findOrFail($run->team_id));

        if ($serverId === null || ! array_any($servers, static fn (ImportServerData $server): bool => $server->id === $serverId)) {
            throw DomainRuleViolation::on('serverId', 'Pick one of your servers that run apps.');
        }

        return $serverId;
    }

    private function repository(ImportRun $run, ?string $repositoryId): string
    {
        if ($repositoryId === null) {
            throw DomainRuleViolation::on('repositoryId', 'Pick a repository your git connections reach.');
        }

        $found = $this->repositories->repository(Team::query()->findOrFail($run->team_id), $repositoryId);

        if (! $found instanceof SourceRepository) {
            throw DomainRuleViolation::on('repositoryId', 'Pick a repository your git connections reach.');
        }

        return $repositoryId;
    }

    /**
     * A database the user unlocked at the source ("Check again") is tried
     * again at once instead of waiting for a Retry.
     */
    private function retryWaitingOn(ImportRun $run, NeedsYouQuestion $question): void
    {
        $items = ImportRunItem::query()
            ->where('import_run_id', $run->id)
            ->where('status', ImportItemStatus::Failed->value)
            ->lockForUpdate()
            ->get();

        foreach ($items as $item) {
            if ($item->state->question === $question->id) {
                $item->transitionTo(ImportItemStatus::Pending);
            }
        }
    }
}
