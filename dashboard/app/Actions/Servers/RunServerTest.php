<?php

declare(strict_types=1);

namespace App\Actions\Servers;

use App\Data\Protocol\V1\Tasks\ServerTestSpec;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\ServerStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Models\User;
use App\Services\Tasks\DaemonTasks;
use Illuminate\Support\Facades\DB;

/**
 * "Test this server" (D168, docs/15 §2.7): a `server_test` task pinned to
 * the server. launchroomd measures its CPU and disk for about a minute and
 * returns the numbers; the server page compares them with the reference.
 * Only on request, never automatic; a test that is still open is returned
 * instead of a second one. Starting one answers the one-time offer.
 */
final readonly class RunServerTest
{
    /** The task's deadline: launchroomd's phases take at most 55 s, plus waiting for a lease. */
    public const int TIMEOUT_SECONDS = 300;

    public function __construct(
        private DaemonTasks $tasks,
    ) {}

    public function handle(Server $server, ?User $user = null): DaemonTask
    {
        if (! $server->supportsDaemonFeature(DaemonFeature::ServerTest)) {
            throw DomainRuleViolation::conflict("{$server->name} runs a launchroom version that can’t test itself yet. Update it first.");
        }

        if ($server->status !== ServerStatus::Online) {
            throw DomainRuleViolation::conflict("{$server->name} is offline, so it can’t be tested now.");
        }

        return DB::transaction(function () use ($server, $user): DaemonTask {
            Server::query()->whereKey($server->id)->lockForUpdate()->first();

            $open = DaemonTask::query()
                ->where('server_id', $server->id)
                ->where('type', DaemonTaskType::ServerTest->value)
                ->whereNull('spec->storage')
                ->open()
                ->latest('id')
                ->first();

            if ($server->server_test_dismissed_at === null) {
                $server->forceFill(['server_test_dismissed_at' => now()])->save();
            }

            return $open ?? $this->tasks->create($server->team_id, new ServerTestSpec, self::TIMEOUT_SECONDS, pin: $server, requestedById: $user?->id);
        });
    }
}
