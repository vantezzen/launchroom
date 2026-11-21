<?php

declare(strict_types=1);

namespace App\Queries\Hibernation;

use App\Data\Hibernation\EnvironmentHibernationData;
use App\Data\Hibernation\HibernationReasonData;
use App\Data\Hibernation\HibernationSpanData;
use App\Data\Hibernation\HibernationStatusData;
use App\Data\Hibernation\ServiceHibernationData;
use App\Enums\EnvironmentKind;
use App\Enums\Hibernation\HibernationEventKind;
use App\Enums\Hibernation\HibernationState;
use App\Models\Environment;
use App\Models\Hibernation\HibernationEvent;
use App\Models\Hibernation\HibernationGroup;
use App\Models\Previews\PreviewSettings;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Hibernation\HibernationEligibility;
use App\Services\Hibernation\HibernationRecommendation;
use App\Support\Hibernation\HibernationTimeline;
use App\Support\Hibernation\WakeDuration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

/**
 * Settings → Hibernation, the panel's Hibernation row and a preview's
 * hibernation (docs/24 §13): the setting, eligibility, recommendation and
 * what the server last reported, with the last 24 hours as spans.
 */
final readonly class HibernationView
{
    public function __construct(
        private HibernationEligibility $eligibility,
        private HibernationRecommendation $recommendation,
    ) {}

    public function service(ServiceInstance $instance, User $user): ServiceHibernationData
    {
        $instance->loadMissing(['service', 'environment.project', 'environment.lastAppliedRevision', 'activeDeployment']);
        $environment = $instance->environment;
        $check = $this->eligibility->forInstance($instance);
        $mode = $instance->hibernationMode();
        $route = ['project' => $environment->project->public_id, 'environment' => $environment->public_id, 'service' => $instance->service->public_id];
        $preview = $environment->kind === EnvironmentKind::Preview;
        $group = HibernationGroup::query()
            ->where('team_id', $instance->team_id)
            ->where('key', $preview ? $environment->public_id : $instance->public_id)
            ->with('server:id,name')
            ->first();
        $blocker = $check->blocker($mode);

        return new ServiceHibernationData(
            mode: $mode,
            idleMinutes: $instance->hibernationIdleMinutes(),
            idleOptions: WakeDuration::IDLE_OPTIONS,
            eligibility: $check,
            recommendation: $this->recommendation->for($instance, $check),
            status: $group instanceof HibernationGroup ? $this->status($group, $preview ? 'this preview' : $instance->service->name) : null,
            paused: $mode->isOn() && $blocker instanceof HibernationReasonData ? $blocker->text : null,
            canManage: Gate::forUser($user)->allows('update', $instance),
            canOperate: Gate::forUser($user)->allows('deploy', $environment),
            updateUrl: route('hibernation.services.update', $route, false),
            dismissUrl: route('hibernation.services.dismiss', $route, false),
            wakeUrl: route('hibernation.services.wake', $route, false),
            hibernateUrl: route('hibernation.services.hibernate', $route, false),
            preview: $preview ? $this->environment($environment, $user) : null,
        );
    }

    public function environment(Environment $environment, User $user): EnvironmentHibernationData
    {
        $environment->loadMissing('project');
        $settings = PreviewSettings::query()->where('project_id', $environment->project_id)->first() ?? new PreviewSettings;
        $group = HibernationGroup::query()->where('team_id', $environment->team_id)->where('key', $environment->public_id)->with('server:id,name')->first();
        $route = ['project' => $environment->project->public_id, 'environment' => $environment->public_id];

        return new EnvironmentHibernationData(
            projectEnabled: $settings->hibernation_enabled,
            idleMinutes: $settings->hibernation_idle_minutes,
            mode: $settings->hibernation_mode,
            off: $environment->hibernation === 'off',
            reason: $environment->kind === EnvironmentKind::Preview ? $this->eligibility->forPreview($environment) : null,
            status: $group instanceof HibernationGroup ? $this->status($group, 'this preview') : null,
            canManage: Gate::forUser($user)->allows('update', $environment),
            canOperate: Gate::forUser($user)->allows('deploy', $environment),
            updateUrl: route('hibernation.environments.update', $route, false),
            wakeUrl: route('hibernation.environments.wake', $route, false),
            hibernateUrl: route('hibernation.environments.hibernate', $route, false),
            projectSettingsUrl: route('projects.settings', ['project' => $environment->project->public_id, 'section' => 'previews'], false),
        );
    }

    public function status(HibernationGroup $group, string $name): HibernationStatusData
    {
        $to = CarbonImmutable::now();
        $from = $to->subDay();
        $events = HibernationEvent::query()
            ->where('server_id', $group->server_id)
            ->where('key', $group->key)
            ->where('at', '>=', $from)
            ->orderBy('at')
            ->get(['at', 'kind', 'duration_ms', 'need_mb', 'available_mb']);
        $before = HibernationEvent::query()
            ->where('server_id', $group->server_id)
            ->where('key', $group->key)
            ->where('at', '<', $from)
            ->whereIn('kind', [HibernationEventKind::Hibernated->value, HibernationEventKind::Woke->value])
            ->latest('at')
            ->first(['at', 'kind', 'duration_ms']);

        $timeline = [];

        foreach ([...($before instanceof HibernationEvent ? [$before] : []), ...$events] as $event) {
            $timeline[] = ['at' => CarbonImmutable::parse($event->at), 'kind' => $event->kind->value, 'durationMs' => $event->duration_ms];
        }

        $wakes = $events->where('kind', HibernationEventKind::Woke);
        $ready = $wakes->pluck('duration_ms')->filter(static fn (mixed $ms): bool => is_int($ms));
        $refused = $events->last(static fn (HibernationEvent $event): bool => $event->kind === HibernationEventKind::WakeRefused);
        $wokeAfter = $refused instanceof HibernationEvent && $wakes->contains(static fn (HibernationEvent $event): bool => $event->at->greaterThan($refused->at));
        $refused = $refused instanceof HibernationEvent && ! $wokeAfter && $group->state !== HibernationState::Awake ? $refused : null;

        return new HibernationStatusData(
            state: $group->state,
            since: $group->since->toIso8601ZuluString(),
            partial: $group->partial,
            server: $group->server->name,
            freedMb: $group->state->isAsleep() ? $group->freed_mb : 0,
            hibernatesAt: $group->hibernates_at?->toIso8601ZuluString(),
            lastActivityAt: $group->last_activity_at?->toIso8601ZuluString(),
            hold: $group->hold,
            holdText: $group->state === HibernationState::Awake ? $group->hold?->text($name) : null,
            lastWake: $group->last_wake,
            refusedNeedMb: $refused?->need_mb,
            refusedAvailableMb: $refused?->available_mb,
            history: array_map(static fn (array $span): HibernationSpanData => new HibernationSpanData($span['from'], $span['to'], $span['asleep']), HibernationTimeline::spans($timeline, $from, $to, $group->state->isAsleep())),
            wakesToday: $wakes->filter(static fn (HibernationEvent $event): bool => $event->at->isToday())->count(),
            averageReadyMs: $ready->isEmpty() ? null : (int) round((float) $ready->avg()),
        );
    }
}
