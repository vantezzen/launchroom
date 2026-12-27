<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Protocol\V1\ServerTestResult;
use App\Data\Servers\ServerTestData;
use App\Data\Servers\ServerTestTaskData;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\ServerStatus;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Support\Servers\ServerTestReference;

/**
 * Props of the server page's "Test this server" (D168, docs/15 §2.7): the
 * newest `server_test` task and the newest one that measured something,
 * in plain words against the reference. Results live on the task
 * (`daemon_tasks.result.serverTest`) with its date. Null when the server
 * can't run a test and never ran one, so the section stays away.
 */
final readonly class ServerTests
{
    /** The offer shows for this long after a server was approved. */
    public const int OFFER_DAYS = 14;

    public function for(Server $server, bool $canUpdate): ?ServerTestData
    {
        $supported = $server->supportsDaemonFeature(DaemonFeature::ServerTest);
        $tasks = DaemonTask::query()
            ->where('server_id', $server->id)
            ->where('type', DaemonTaskType::ServerTest->value)
            // A storage's own test shows on its page (D170).
            ->whereNull('spec->storage');
        $latest = (clone $tasks)->latest('id')->first();
        $done = $latest?->status === DaemonTaskStatus::Succeeded ? $latest : (clone $tasks)
            ->where('status', DaemonTaskStatus::Succeeded->value)
            ->latest('id')
            ->first();
        $result = $done?->result?->serverTest;

        if (! $supported && ! $result instanceof ServerTestResult) {
            return null;
        }

        $unavailable = match (true) {
            ! $canUpdate => null,
            ! $supported => 'Update launchroom on this server to test it again.',
            $server->status !== ServerStatus::Online => "Tests once {$server->name} is back online.",
            default => null,
        };
        $canRun = $canUpdate && $supported && $server->status === ServerStatus::Online;
        $approvedAt = $server->approved_at ?? $server->created_at;

        return new ServerTestData(
            canRun: $canRun,
            unavailable: $unavailable,
            offer: $canRun
                && ! $latest instanceof DaemonTask
                && $server->server_test_dismissed_at === null
                && $approvedAt !== null && $approvedAt->greaterThan(now()->subDays(self::OFFER_DAYS)),
            task: $latest instanceof DaemonTask ? new ServerTestTaskData(
                status: $latest->status,
                requestedAt: $latest->created_at,
                finishedAt: $latest->finished_at,
                error: $latest->error !== null ? mb_substr($latest->error, 0, 300) : null,
            ) : null,
            report: $result instanceof ServerTestResult ? ServerTestReference::report($result) : null,
        );
    }
}
