<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Attributes\PublicIdOf;
use App\Data\Protocol\ProtocolDocument;
use App\Support\Protocol\Grammar;
use App\Support\Protocol\Limits;
use App\Support\Protocol\SectionRules;
use App\Support\PublicId;
use Illuminate\Contracts\Validation\ValidationRule;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;
use Spatie\LaravelData\Support\Validation\ValidationContext;

/**
 * POST /daemon/v1/reports (protocol/schema/v1/report.json).
 */
final class Report extends Data
{
    /** RFC 3339 as Go emits it (time.RFC3339Nano): up to 9 fraction digits, `Z` or an offset. */
    public const string TIME_PATTERN = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,9})?(?:Z|[+-][0-9]{2}:[0-9]{2})$/D';

    /**
     * @param  list<WorkloadStatus>  $workloads
     * @param  list<VolumeDeletionResult>|null|Optional  $volumeDeletions
     * @param  array<string, mixed>|null|Optional  $metrics
     * @param  list<WorkloadEvent>|null|Optional  $events
     * @param  list<StaticSiteStatus>|null|Optional  $staticSites
     * @param  list<BucketMirrorStatus>|null|Optional  $bucketMirrors
     */
    public function __construct(
        #[In([ProtocolDocument::API_VERSION])]
        public string $apiVersion,
        #[In(['Report'])]
        public string $kind,
        #[PublicIdOf('srv')]
        public string $serverId,
        #[Regex(self::TIME_PATTERN)]
        public string $observedAt,
        #[Min(1)]
        public int $seq,
        public bool $full,
        #[Min(0)]
        public int $appliedVersion,
        public array $workloads,
        public HostStatus|null|Optional $host = new Optional,
        public StateRejection|null|Optional $stateRejected = new Optional,
        public array|null|Optional $volumeDeletions = new Optional,
        public IngressStatus|null|Optional $ingress = new Optional,
        /** Per-minute usage samples (normalized by App\Support\Metrics\MetricSamples, invalid items are dropped). */
        public array|null|Optional $metrics = new Optional,
        /**
         * WAL shipping of point-in-time recovery (docs/14 §10.2), recorded by App\Actions\Backups\RecordWalArchives.
         *
         * @var list<array<string, mixed>>|null|Optional
         */
        public array|null|Optional $walArchives = new Optional,
        /** Container lifecycle events (D68), recorded by App\Actions\Servers\RecordWorkloadEvents. */
        public array|null|Optional $events = new Optional,
        /**
         * What the control-plane watchdog saw and did (system.watchdog; restarts
         * and fallback notices are repeated until accepted).
         *
         * @var array<string, mixed>|null|Optional
         */
        public array|null|Optional $controlPlane = new Optional,
        /**
         * The state of every hibernation group (docs/24 §4.1), a full snapshot,
         * recorded by App\Actions\Hibernation\RecordHibernation.
         *
         * @var list<array<string, mixed>>|null|Optional
         */
        public array|null|Optional $hibernation = new Optional,
        /**
         * Hibernation group events not delivered yet (repeated until accepted).
         *
         * @var list<array<string, mixed>>|null|Optional
         */
        public array|null|Optional $hibernationEvents = new Optional,
        /** The state of every static site of the current NodeState (D149), a full snapshot, recorded by App\Actions\Servers\RecordStaticSites. */
        public array|null|Optional $staticSites = new Optional,
        /** The sync state of every bucket mirror of the current NodeState (D160), recorded by App\Actions\Buckets\RecordBucketMirrors. */
        public array|null|Optional $bucketMirrors = new Optional,
        /** The server's storages, disks and network shares (D170). */
        public StorageReport|null|Optional $storage = new Optional,
    ) {}

    /**
     * @return array<string, list<string|ValidationRule>>
     */
    public static function rules(?ValidationContext $context = null): array
    {
        // Present even when empty (protocol/README.md: required arrays are always present).
        return SectionRules::for([
            'workloads' => ['present', 'array', 'max:'.Limits::LIST_ITEMS],
            // Items are checked one by one by MetricSamples (cheap for thousands of rows).
            'metrics' => ['nullable', 'array'],
            'metrics.host' => ['sometimes', 'array', 'max:120'],
            'metrics.workloads' => ['sometimes', 'array', 'max:8192'],
            // Request metrics of edges (docs/15 §1.2).
            'metrics.requests' => ['sometimes', 'array', 'max:8192'],
            // Request analytics of edges (docs/15 §5.2).
            'metrics.analytics' => ['sometimes', 'array', 'max:1024'],
            // Web firewall samples of edges (docs/03 §13.4), checked by App\Support\Security\WafSamples.
            'metrics.waf' => ['sometimes', 'array', 'max:1024'],
            'walArchives' => ['sometimes', 'nullable', 'array', 'max:256'],
            'events' => ['sometimes', 'nullable', 'array', 'max:256'],
            'walArchives.*.workload' => ['required', 'string', 'regex:'.PublicId::regex('wl')],
            'walArchives.*.state' => ['required', 'string', 'in:active,waiting,failing'],
            'walArchives.*.checkedAt' => ['required', 'string', 'regex:'.self::TIME_PATTERN],
            'walArchives.*.lastArchivedAt' => ['sometimes', 'nullable', 'string', 'regex:'.self::TIME_PATTERN],
            'walArchives.*.lastSegment' => ['sometimes', 'string', 'regex:'.Grammar::WAL_SEGMENT],
            'walArchives.*.pendingSegments' => ['required', 'integer', 'min:0'],
            'walArchives.*.message' => ['sometimes', 'string', 'max:1024'],
            'controlPlane' => ['sometimes', 'nullable', 'array', 'required_array_keys:checkedAt'],
            'controlPlane.checkedAt' => ['sometimes', 'string', 'regex:'.self::TIME_PATTERN],
            'controlPlane.ready' => ['sometimes', 'nullable', 'boolean'],
            'controlPlane.services' => ['sometimes', 'nullable', 'array', 'max:16'],
            'controlPlane.services.*.name' => ['required', 'string', 'in:dashboard,horizon,reverb,scheduler,zot,postgres,valkey'],
            'controlPlane.services.*.state' => ['required', 'string', 'in:running,unhealthy,restarting,stopped,missing'],
            'controlPlane.services.*.startedAt' => ['sometimes', 'nullable', 'string', 'regex:'.self::TIME_PATTERN],
            'controlPlane.services.*.restarts' => ['required', 'integer', 'min:0'],
            'controlPlane.services.*.oomKilled' => ['sometimes', 'boolean'],
            'controlPlane.restarts' => ['sometimes', 'nullable', 'array', 'max:64'],
            'controlPlane.restarts.*.service' => ['required', 'string', 'in:dashboard,horizon,reverb,scheduler,zot'],
            'controlPlane.restarts.*.at' => ['required', 'string', 'regex:'.self::TIME_PATTERN],
            'controlPlane.restarts.*.reason' => ['required', 'string', 'in:unhealthy,not_ready,exited'],
            'controlPlane.notices' => ['sometimes', 'nullable', 'array', 'max:32'],
            'controlPlane.notices.*.kind' => ['required', 'string', 'in:down,still_down,back'],
            'controlPlane.notices.*.at' => ['required', 'string', 'regex:'.self::TIME_PATTERN],
            'controlPlane.notices.*.sent' => ['required', 'boolean'],
            'controlPlane.notices.*.error' => ['sometimes', 'string', 'max:512'],
            'hibernation' => ['sometimes', 'nullable', 'array', 'max:'.Limits::HIBERNATION_GROUPS],
            'hibernation.*.key' => ['required', 'string', 'distinct', 'regex:'.Grammar::HIBERNATION_KEY],
            'hibernation.*.state' => ['required', 'string', 'in:awake,hibernating,asleep,waking'],
            'hibernation.*.since' => ['required', 'string', 'regex:'.self::TIME_PATTERN],
            'hibernation.*.partial' => ['sometimes', 'boolean'],
            'hibernation.*.lastActivityAt' => ['sometimes', 'nullable', 'string', 'regex:'.self::TIME_PATTERN],
            'hibernation.*.hibernatesAt' => ['sometimes', 'nullable', 'string', 'regex:'.self::TIME_PATTERN],
            'hibernation.*.hold' => ['sometimes', 'string', 'in:no_route,edge_unavailable,task,changing'],
            'hibernation.*.freedMb' => ['sometimes', 'integer', 'min:0'],
            'hibernation.*.lastWake' => ['sometimes', 'nullable', 'array'],
            'hibernation.*.lastWake.at' => ['required_with:hibernation.*.lastWake', 'string', 'regex:'.self::TIME_PATTERN],
            'hibernation.*.lastWake.trigger' => ['required_with:hibernation.*.lastWake', 'string', 'in:idle,manual,request,change,schedule,task,policy,edge'],
            'hibernation.*.lastWake.outcome' => ['sometimes', 'string', 'in:ready,refused,failed'],
            'hibernation.*.lastWake.readyMs' => ['sometimes', 'integer', 'min:0'],
            'staticSites' => ['sometimes', 'nullable', 'array', 'max:'.Limits::LIST_ITEMS],
            'bucketMirrors' => ['sometimes', 'nullable', 'array', 'max:'.Limits::BUCKET_MIRRORS],
            'hibernationEvents' => ['sometimes', 'nullable', 'array', 'max:64'],
            'hibernationEvents.*.seq' => ['required', 'integer', 'min:1'],
            'hibernationEvents.*.group' => ['required', 'string', 'regex:'.Grammar::HIBERNATION_KEY],
            'hibernationEvents.*.at' => ['required', 'string', 'regex:'.self::TIME_PATTERN],
            'hibernationEvents.*.kind' => ['required', 'string', 'in:hibernated,woke,wake_refused,wake_failed'],
            'hibernationEvents.*.trigger' => ['required', 'string', 'in:idle,manual,request,change,schedule,task,policy,edge'],
            'hibernationEvents.*.durationMs' => ['sometimes', 'integer', 'min:0'],
            'hibernationEvents.*.freedMb' => ['sometimes', 'integer', 'min:0'],
            'hibernationEvents.*.needMb' => ['sometimes', 'integer', 'min:0'],
            'hibernationEvents.*.availableMb' => ['sometimes', 'integer', 'min:0'],
            'hibernationEvents.*.workload' => ['sometimes', 'string', 'regex:'.PublicId::regex('wl')],
            'hibernationEvents.*.message' => ['sometimes', 'string', 'max:1024'],
        ], is_array($context?->payload) ? $context->payload : null);
    }
}
