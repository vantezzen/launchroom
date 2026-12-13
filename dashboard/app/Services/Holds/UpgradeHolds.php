<?php

declare(strict_types=1);

namespace App\Services\Holds;

use App\Data\Holds\Hold;
use App\Enums\Databases\DatabaseUpgradeStatus;
use App\Enums\EnvironmentKind;
use App\Enums\HoldKind;
use App\Enums\PreviewStrategy;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\Environment;
use App\Models\ServiceInstance;

/**
 * Services held while a major database upgrade copies and switches
 * (docs/14 §15, D148): the database's dependents in its environment (like
 * an import that stops the apps), and those of previews that share the
 * database with that environment. The database itself keeps running until
 * the switch stops it. Their domains answer with the maintenance page.
 */
final class UpgradeHolds implements HoldSource
{
    public static function active(): array
    {
        $runs = DatabaseUpgradeRun::query()
            ->whereIn('status', array_map(static fn (DatabaseUpgradeStatus $status): string => $status->value, array_values(array_filter(DatabaseUpgradeStatus::cases(), static fn (DatabaseUpgradeStatus $status): bool => $status->holds()))))
            ->with('serviceInstance.service')
            ->orderBy('id')
            ->get();

        $holds = [];

        foreach ($runs as $run) {
            $name = $run->serviceInstance->service->name;
            $reason = $run->status === DatabaseUpgradeStatus::RollingBack ? "{$name} is being rolled back" : "{$name} is being upgraded";
            $holds[] = new Hold(HoldKind::Upgrade, self::heldBy($run), $reason, $run->status === DatabaseUpgradeStatus::RollingBack ? 'the roll back' : 'the upgrade');
        }

        return $holds;
    }

    /**
     * @return list<int>
     */
    public static function heldBy(DatabaseUpgradeRun $run): array
    {
        $database = ServiceInstance::query()->whereKey($run->service_instance_id)->first(['id', 'service_id', 'environment_id']);

        if (! $database instanceof ServiceInstance) {
            return [];
        }

        $held = Holds::dependentsOf($database);

        // Previews that share this database (docs/06 §5) use it too.
        $previews = Environment::query()
            ->where('base_environment_id', $database->environment_id)
            ->where('kind', EnvironmentKind::Preview->value)
            ->where('secrets_withheld', false)
            ->pluck('id');

        $shared = ServiceInstance::query()
            ->current()
            ->whereIn('environment_id', $previews)
            ->where('service_id', $database->service_id)
            ->where('preview_strategy', PreviewStrategy::Share->value)
            ->get(['id', 'service_id', 'environment_id']);

        foreach ($shared as $instance) {
            $held = [...$held, ...Holds::dependentsOf($instance)];
        }

        $held = array_values(array_unique($held));
        sort($held);

        return $held;
    }

    /**
     * Every instance an upgrade holds (their domains show the maintenance page).
     *
     * @return list<int>
     */
    public static function instanceIds(): array
    {
        $ids = [];

        foreach (self::active() as $hold) {
            foreach ($hold->instanceIds as $id) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }
}
