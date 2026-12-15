<?php

declare(strict_types=1);

namespace App\Queries;

use App\Contracts\Git\OpensPullRequests;
use App\Data\Dockerfiles\DockerfileAttemptData;
use App\Data\Dockerfiles\DockerfileAttemptRecordData;
use App\Data\Dockerfiles\DockerfileGenerationData;
use App\Data\Dockerfiles\DockerfileGenerationPanelData;
use App\Data\Services\GitSource;
use App\Enums\Dockerfiles\DockerfileGenerationStatus;
use App\Enums\ServicePlanStatus;
use App\Enums\TaskFailureClass;
use App\Models\Dockerfiles\AiProviderSettings;
use App\Models\Dockerfiles\DockerfileGeneration;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Dockerfiles\DockerfileGenerationGate;
use App\Services\Git\GitProviders;
use App\Support\Git\PullRequestUrl;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * The sheet's view of generations (docs/20 §7). Never exposes the scrubbed
 * context or log tails: only what was sent (paths, sizes) and why an
 * attempt failed.
 */
final readonly class DockerfileGenerationView
{
    public function __construct(
        private GitProviders $providers,
    ) {}

    public function panel(ServiceInstance $instance, User $user): DockerfileGenerationPanelData
    {
        $instance->loadMissing(['service', 'environment.project.team']);
        $team = $instance->environment->project->team;
        $settings = AiProviderSettings::current();
        $reason = DockerfileGenerationGate::unavailableReason($team, $instance);

        $latest = DockerfileGeneration::query()
            ->where('team_id', $instance->team_id)
            ->where('service_instance_id', $instance->id)
            ->latest('id')
            ->first();

        return new DockerfileGenerationPanelData(
            available: $reason === null,
            reason: $reason,
            model: $settings->effectiveModel(),
            providerLabel: $settings->provider->label(),
            canStart: $reason === null && $user->can('update', $instance),
            canEnable: match ($reason) {
                DockerfileGenerationGate::NOT_CONFIGURED => $user->is_instance_owner,
                DockerfileGenerationGate::TEAM_OFF => $user->can('update', $team),
                default => false,
            },
            planFailed: $instance->plan?->status === ServicePlanStatus::Failed && $instance->plan->failureClass === TaskFailureClass::PlanError->value,
            latest: $latest instanceof DockerfileGeneration ? $this->generation($latest, $user) : null,
        );
    }

    public function generation(DockerfileGeneration $generation, User $user): DockerfileGenerationData
    {
        $generation->loadMissing(['serviceInstance', 'service']);
        $instance = $generation->serviceInstance;
        $source = $generation->service->source;
        $attempts = array_values($generation->attempts?->items() ?? []);
        $drafts = array_values(array_filter($attempts, static fn (DockerfileAttemptRecordData $a): bool => $a->dockerfile !== null));
        $previous = count($drafts) >= 2 ? $drafts[count($drafts) - 2]->dockerfile : null;
        $last = $attempts === [] ? null : $attempts[count($attempts) - 1];
        $canUpdate = Gate::forUser($user)->allows('update', $instance);
        $verified = $generation->status === DockerfileGenerationStatus::Verified;
        $context = $generation->context;

        $provider = null;

        if ($source instanceof GitSource) {
            try {
                $git = $this->providers->forSource($source);
                $provider = $git instanceof OpensPullRequests ? $source->provider->label() : null;
            } catch (Throwable) {
                $provider = null;
            }
        }

        return new DockerfileGenerationData(
            id: $generation->public_id,
            status: $generation->status,
            trigger: $generation->trigger,
            model: $generation->model,
            attempt: $generation->attempt,
            maxAttempts: $generation->max_attempts,
            commitSha: $generation->commit_sha,
            branch: $generation->branch,
            dockerfile: $generation->dockerfile ?? $last?->dockerfile,
            previousDockerfile: $previous,
            port: $generation->port,
            startCommand: $generation->start_command,
            explanation: $generation->explanation,
            confidence: $generation->confidence,
            error: $generation->error,
            attempts: array_map(static fn (DockerfileAttemptRecordData $a): DockerfileAttemptData => new DockerfileAttemptData(
                n: $a->n,
                outcome: $a->outcome,
                message: $a->message === null ? null : mb_substr($a->message, 0, 1200),
                lint: $a->lint,
            ), $attempts),
            filesSent: array_values($generation->files_sent?->items() ?? []),
            filesListed: $context === null ? 0 : count($context->tree),
            inputTokens: $generation->input_tokens,
            outputTokens: $generation->output_tokens,
            costUsd: self::cost($generation->model, $generation->input_tokens, $generation->output_tokens),
            buildMs: $this->lastInt($attempts, 'buildMs'),
            startedAfterMs: $this->lastInt($attempts, 'startedAfterMs'),
            createdAt: ($generation->created_at ?? now())->toIso8601ZuluString(),
            finishedAt: $generation->finished_at?->toIso8601ZuluString(),
            acceptedAt: $generation->accepted_at?->toIso8601ZuluString(),
            inUse: $instance->build->generatedDockerfile === $generation->public_id && $instance->build->builder === 'dockerfile',
            pullRequestUrl: PullRequestUrl::http($generation->pull_request_url),
            canUse: $verified && $canUpdate && $instance->removed_at === null,
            canCancel: $generation->status->isRunning() && $canUpdate,
            canOpenPullRequest: $verified && $canUpdate && $provider !== null && $generation->pull_request_url === null,
            pullRequestProvider: $provider,
            repositoryPath: self::repositoryPath($source),
        );
    }

    public static function repositoryPath(mixed $source): string
    {
        $root = $source instanceof GitSource ? trim($source->rootDirectory, '/') : '';

        return $root === '' ? 'Dockerfile' : $root.'/Dockerfile';
    }

    public static function cost(string $model, int $input, int $output): ?float
    {
        $prices = config('launchroom.dockerfile_generation.prices');
        $price = is_array($prices) ? ($prices[$model] ?? null) : null;

        if (! is_array($price) || ! is_numeric($price[0] ?? null) || ! is_numeric($price[1] ?? null)) {
            return null;
        }

        return round(($input * (float) $price[0] + $output * (float) $price[1]) / 1_000_000, 4);
    }

    /**
     * @param  list<DockerfileAttemptRecordData>  $attempts
     * @param  'buildMs'|'startedAfterMs'  $key
     */
    private function lastInt(array $attempts, string $key): ?int
    {
        foreach (array_reverse($attempts) as $attempt) {
            $value = $key === 'buildMs' ? $attempt->buildMs : $attempt->startedAfterMs;

            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }
}
