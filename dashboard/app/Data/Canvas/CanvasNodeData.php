<?php

declare(strict_types=1);

namespace App\Data\Canvas;

use App\Data\Alerts\OpenAlertData;
use App\Data\Backups\ServiceBackupStatusData;
use App\Data\Buckets\BucketStorageData;
use App\Enums\AnalyticsView;
use App\Enums\ChangeEffect;
use App\Enums\ServiceKind;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/**
 * One service on the canvas of an environment (docs/08 §3.3).
 */
final class CanvasNodeData extends Data
{
    public function __construct(
        /** Service public id (stable across environments). */
        public string $id,
        public string $instanceId,
        public string $name,
        public string $slug,
        public ServiceKind $kind,
        public ServiceCapabilitiesData $capabilities,
        /** Glyph key: an engine, framework or source ("postgres", "laravel", "github", "docker"). */
        public string $logo,
        /** What it runs: "PostgreSQL 18", "nginx:1.27", "acme/shop". */
        public string $subtitle,
        public NodeStatusData $status,
        public ?string $domain,
        /** Address on the environment network: `http://api:8000` or `postgres:5432`. */
        public ?string $privateAddress,
        public int $replicas,
        /** Mount path of the first volume, if any. */
        public ?string $volume,
        /** The storage a database's data is on; null on the server's built-in disk (D170). */
        public ?string $disk,
        /** Server names the active deployment runs on ("hel-1, fra-2"). */
        public ?string $server,
        /** Strongest staged effect, null when nothing is staged for this service. */
        public ?ChangeEffect $staged,
        /** Removal staged: the node goes away with the next deploy. */
        public bool $removed,
        public bool $enabled,
        /** Parent app of a worker or cron. */
        public ?string $parentId,
        public ?CanvasPositionData $position,
        /** Databases: backup health ("Backed up 3 hours ago", docs/14 §3). */
        public ?ServiceBackupStatusData $backup = null,
        /** Degraded: its server is down, or replicas found no other server (docs/02 §6). */
        public ?PlacementIssueData $placementIssue = null,
        /**
         * Firing alerts about this service (docs/15 §3.6), most severe first.
         *
         * @var list<OpenAlertData>
         */
        public array $openAlerts = [],
        /** The view the service's Analytics links open (AnalyticsView::forService). */
        public AnalyticsView $analyticsView = AnalyticsView::Resources,
        /** What is staged, in words ("1 variable and 2 settings", ChangeTally); null when nothing or only the service itself. */
        public ?string $stagedSummary = null,
        /** Crons: the cron expression they run on. */
        public ?string $schedule = null,
        /** A request-path cron's request ("GET /api/cron", D139). */
        public ?string $request = null,
        /** Variables of this service whose references point nowhere (staged changes only; Apply refuses them). */
        public int $brokenReferences = 0,
        /** Open "Action needed" findings ("5 security updates", design-system §3.3). */
        public int $securityUpdates = 0,
        /** The finding's public id when there is exactly one (the chip opens it). */
        public ?string $securityFinding = null,
        /** Databases and volumes: the last test restore that passed (docs/14 §10.4). */
        public ?CarbonInterface $restoreTestedAt = null,
        /** The first deploy while it runs: steps and the newest log line (U30). */
        public ?FirstDeployData $firstDeploy = null,
        /** Served by the edge from its build's files, without a container (D149): no memory, nothing to place. */
        public bool $servedByEdge = false,
        /** Bucket services: where the files live here, a provider or this server (D150). */
        public ?BucketStorageData $storage = null,
        /** External services: the preset and where it is ("At Postmark", D159). */
        public ?ExternalNodeData $external = null,
    ) {}
}
