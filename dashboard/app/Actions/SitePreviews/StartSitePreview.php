<?php

declare(strict_types=1);

namespace App\Actions\SitePreviews;

use App\Data\Protocol\V1\Tasks\ScreenshotSpec;
use App\Data\Protocol\V1\Tasks\ScreenshotViewport;
use App\Enums\DaemonFeature;
use App\Enums\DeploymentStatus;
use App\Enums\DomainKind;
use App\Jobs\SitePreviews\SitePreviewFallbackJob;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Models\SitePreview;
use App\Services\Previews\PreviewRoutes;
use App\Services\Tasks\DaemonTasks;
use Illuminate\Support\Facades\DB;

/**
 * Starts the site preview of a deployment that went live a minute ago
 * (D166, docs/08 §13, docs/09 R63): a `screenshot` task on one of the
 * team's servers that can take it, preferring one that runs the
 * deployment; without one, the fallback (og:image, else icon and title)
 * right away. Nothing when the setting is off, the deployment is no
 * longer live or has no public domain; a deployment behind preview or
 * environment protection or an IP allow-list is recorded as `protected`
 * and never fetched. Idempotent per deployment.
 */
final readonly class StartSitePreview
{
    /** Waiting for a lease plus launchroomd's 10 s page budget, image pull and start. */
    public const int TIMEOUT_SECONDS = 600;

    public const int WIDTH = 1440;

    public const int HEIGHT = 900;

    public const int SCALE = 2;

    public const int WAIT_MS = 10_000;

    public function __construct(
        private DaemonTasks $tasks,
        private PreviewRoutes $routes,
    ) {}

    public function handle(Deployment $deployment): ?SitePreview
    {
        if (! InstanceSettings::current()->site_previews) {
            return null;
        }

        $deployment->loadMissing('serviceInstance.service', 'environment.project');
        $instance = $deployment->serviceInstance;

        if ($deployment->status !== DeploymentStatus::Active || $instance->removed_at !== null || ! $instance->service->kind->isWeb()) {
            return null;
        }

        $domain = $this->domain($deployment);

        if (! $domain instanceof Domain) {
            return null;
        }

        $protected = ($domain->allow_from ?? []) !== [] || $this->routes->protectionFor($deployment->environment) !== null;
        $server = $protected ? null : $this->server($deployment);

        return DB::transaction(function () use ($deployment, $domain, $protected, $server): ?SitePreview {
            $existing = SitePreview::query()->where('deployment_id', $deployment->id)->lockForUpdate()->first();

            if ($existing instanceof SitePreview) {
                return null;
            }

            $preview = SitePreview::query()->create([
                'deployment_id' => $deployment->id,
                'team_id' => $deployment->team_id,
                'host' => $domain->hostname,
                'requested_at' => now(),
            ]);

            if ($protected) {
                $preview->forceFill(['skip_reason' => 'protected', 'finished_at' => now()])->save();

                return $preview;
            }

            if (! $server instanceof Server) {
                $preview->forceFill(['skip_reason' => 'no_server'])->save();
                dispatch(new SitePreviewFallbackJob($preview->id))->afterCommit();

                return $preview;
            }

            $task = $this->tasks->create(
                $deployment->team_id,
                new ScreenshotSpec(
                    url: "https://{$domain->hostname}/",
                    image: config()->string('launchroom.daemon.system_images.browser'),
                    viewport: new ScreenshotViewport(self::WIDTH, self::HEIGHT, self::SCALE),
                    waitMs: self::WAIT_MS,
                ),
                self::TIMEOUT_SECONDS,
                pin: $server,
                deploymentId: $deployment->id,
            );

            $preview->forceFill(['capture_task_id' => $task->id])->save();

            return $preview;
        });
    }

    /**
     * The address visitors use: its first custom domain, else the generated
     * one. Redirecting domains don't count.
     */
    private function domain(Deployment $deployment): ?Domain
    {
        return Domain::query()
            ->where('service_instance_id', $deployment->service_instance_id)
            ->whereIn('kind', [DomainKind::Custom->value, DomainKind::Generated->value])
            ->whereNull('redirect_to')
            ->whereNull('redirect')
            ->orderByRaw('case when kind = ? then 0 else 1 end', [DomainKind::Custom->value])
            ->orderBy('id')
            ->first();
    }

    /**
     * An online server of the team whose launchroomd takes screenshots,
     * one that runs the deployment first.
     */
    private function server(Deployment $deployment): ?Server
    {
        $running = $deployment->placements()->pluck('server_id')->all();

        return Server::query()
            ->where('team_id', $deployment->team_id)
            ->online()
            ->whereJsonContains('daemon_features', DaemonFeature::Screenshot->value)
            ->orderBy('id')
            ->get()
            ->sortBy(static fn (Server $server): int => in_array($server->id, $running, true) ? 0 : 1)
            ->first();
    }
}
