<?php

declare(strict_types=1);

namespace App\Services\Databases;

use App\Data\Services\DatabaseSource;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Drivers\DatabaseEngines\PasswordChange;
use App\Enums\DaemonFeature;
use App\Enums\Databases\DatabaseUpgradeStatus;
use App\Enums\Moves\ServerMoveStatus;
use App\Models\Databases\DatabasePasswordRun;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\Deployment;
use App\Models\Moves\ServerMove;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Services\Backups\DatabaseWorkloads;
use App\Support\Refusal;

/**
 * Whether a database's password can be changed now (D180, docs/14 §20).
 * Permissions are the policy's.
 */
final readonly class DatabasePasswords
{
    /** What the server can check and write: printable ASCII. */
    private const string PATTERN = '/\A[\x20-\x7E]{1,256}\z/';

    public function __construct(
        private DatabaseEngines $engines,
        private DatabaseUpgrades $upgrades,
        private PasswordSwitch $switch,
        private PasswordEnv $env,
        private PasswordUsers $users,
    ) {}

    /** How the engine of $instance takes another password, or null when launchroom can't change it. */
    public function changeOf(ServiceInstance $instance): ?PasswordChange
    {
        $source = $instance->databaseSource();

        return $source instanceof DatabaseSource ? $this->engines->for($source->engine)->passwordChange() : null;
    }

    public function refusal(ServiceInstance $instance): ?Refusal
    {
        $instance->loadMissing(['service', 'environment.project', 'environment.lastAppliedRevision', 'activeDeployment']);
        $name = $instance->service->name;
        $change = $this->changeOf($instance);

        if (! $change instanceof PasswordChange) {
            return Refusal::on('service', 'The password of this service can’t be changed here.');
        }

        if ($instance->environment->secrets_withheld) {
            return Refusal::on('service', 'Databases of fork previews keep their password. Delete the preview to get rid of it.');
        }

        if ($instance->stopped_at !== null) {
            return Refusal::on('service', "{$name} is stopped. Start it first.");
        }

        $placement = DatabaseWorkloads::servingPlacement($instance);

        if (! $placement instanceof Placement) {
            return Refusal::on('service', "{$name} isn’t running. Deploy it first.");
        }

        if (! $placement->server->status->isReachable()) {
            return Refusal::on('server', "{$placement->server->name} is offline. Try again once it is back.");
        }

        if ($change->mode->changesWhileRunning() && ! $placement->server->supportsDaemonFeature(DaemonFeature::DbPassword)) {
            return Refusal::on('server', "Update {$placement->server->name} in Settings → Updates to change database passwords.");
        }

        return $this->switch->refusal($instance)
            ?? $this->unusable($instance, $change)
            ?? $this->busy($instance, $placement->server)
            ?? $this->restartRefusal($instance);
    }

    private function unusable(ServiceInstance $instance, PasswordChange $change): ?Refusal
    {
        return preg_match(self::PATTERN, (string) $this->env->applied($instance)) === 1
            ? null
            : Refusal::on('service', "{$change->key} is empty or has characters launchroom can’t pass to the database. Change the password in the database and in the variable by hand.");
    }

    private function busy(ServiceInstance $instance, Server $server): ?Refusal
    {
        // Also before the move gets to this database.
        if (ServerMove::query()->wholeServer()->where('source_server_id', $server->id)->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::open()))->exists()) {
            return Refusal::conflict("{$server->name} is moving to another server. Change the password once that has finished.");
        }

        if (DatabasePasswordRun::openFor($instance->id) instanceof DatabasePasswordRun) {
            return Refusal::conflict('The password is already being changed.');
        }

        $upgrade = DatabaseUpgradeRun::openFor($instance->id);

        if ($upgrade instanceof DatabaseUpgradeRun && $upgrade->status === DatabaseUpgradeStatus::Succeeded) {
            return Refusal::conflict("{$instance->service->name} can still go back to {$upgrade->engine->label()} {$upgrade->from_version}, which has the old password. Keep {$upgrade->to_version} first.");
        }

        $busy = $this->upgrades->busy($instance);

        return $busy instanceof Refusal ? Refusal::conflict(str_replace('Upgrade once', 'Change the password once', $busy->message)) : null;
    }

    /** Every service that has to restart can. */
    private function restartRefusal(ServiceInstance $instance): ?Refusal
    {
        $restarts = [$instance, ...array_map(static fn (PasswordUse $use): ServiceInstance => $use->instance, $this->users->restarts($instance))];

        foreach ($restarts as $service) {
            $name = $service->service->name.($service->environment_id === $instance->environment_id ? '' : " in {$service->environment->name}");

            if (Deployment::query()->where('service_instance_id', $service->id)->unfinished()->exists()) {
                return Refusal::conflict("A deployment of {$name} is in progress. Change the password once it has finished.");
            }

            if ($service->activeDeployment?->canRerunImage() !== true) {
                return Refusal::on('service', "The image {$name} runs is no longer stored, so it can’t restart. Redeploy it first.");
            }
        }

        return null;
    }
}
