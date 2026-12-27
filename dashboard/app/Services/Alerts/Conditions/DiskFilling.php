<?php

declare(strict_types=1);

namespace App\Services\Alerts\Conditions;

use App\Data\Alerts\AlertSignal;
use App\Data\Servers\DiskCauseData;
use App\Data\Servers\DiskGrowerData;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertSeverity;
use App\Models\Storage\Storage;
use App\Queries\DiskForecasts;
use App\Queries\ServerDisk;
use App\Queries\Storage\DiskGrowth;
use App\Queries\Storage\StorageSuggestions;
use App\Queries\Storage\StorageUsage;
use App\Support\Links;
use App\Support\Servers\DiskSize;
use Carbon\CarbonImmutable;
use Closure;

/** The disk will be full within a week at its recent growth (D169), with the service that grows (D172). */
final readonly class DiskFilling extends AlertCondition
{
    public function __construct(
        private DiskForecasts $forecasts,
        private ServerDisk $disk,
        private StorageUsage $usage,
        private StorageSuggestions $suggestions,
        private DiskGrowth $growth,
    ) {}

    public function rule(): AlertRule
    {
        return AlertRule::DiskFilling;
    }

    public function resolvedReason(): string
    {
        return 'The disk no longer fills up that fast.';
    }

    public function failing(array $rules, array $firing, CarbonImmutable $now): array
    {
        $servers = $this->activeServers();
        $key = static fn (int $id): string => $servers[$id]->team_id.'|server:'.$servers[$id]->public_id;
        $warned = array_values(array_filter(array_keys($servers), static fn (int $id): bool => isset($firing[$key($id)])));
        $out = [];

        foreach ($this->forecasts->for(array_keys($servers), $warned, $now) as $id => $forecast) {
            $server = $servers[$id];
            $out[$key($id)] = function () use ($server, $forecast): AlertSignal {
                $grower = $this->growth->grower($server, $forecast->perDayMb);
                $cause = $grower instanceof DiskGrowerData ? null : $this->disk->cause($server);

                return new AlertSignal(
                    team: $this->team($server->team_id),
                    rule: AlertRule::DiskFilling,
                    subject: 'server:'.$server->public_id,
                    title: $grower instanceof DiskGrowerData ? "{$grower->name} will fill the disk of {$server->name} {$forecast->when()}" : "The disk of {$server->name} will be full {$forecast->when()}",
                    summary: ($grower instanceof DiskGrowerData ? $forecast->sentence('The disk').' '.$grower->sentence() : $forecast->sentence()).($cause instanceof DiskCauseData ? ' The most space goes to '.$cause->label.($cause->detail !== null ? " ({$cause->detail})" : '').': '.DiskSize::text($cause->sizeMb).'.' : '').rtrim(' '.$this->suggestions->line($server)),
                    severity: AlertSeverity::Warning,
                    href: Links::builtInDisk($server),
                    server: $server,
                    facts: ['Growth' => DiskSize::text($forecast->perDayMb).' a day', 'Free' => DiskSize::text($forecast->freeMb)],
                );
            };
        }

        return [...$out, ...$this->storages($firing, $now)];
    }

    /**
     * Extra disks and network shares (D170).
     *
     * @param  array<string, true>  $firing
     * @return array<string, Closure(): AlertSignal>
     */
    private function storages(array $firing, CarbonImmutable $now): array
    {
        $storages = Storage::query()->current()->with('owner')->get()->keyBy('id');
        $key = static fn (Storage $storage): string => "{$storage->team_id}|storage:{$storage->public_id}";
        $warned = array_values($storages->filter(static fn (Storage $storage): bool => isset($firing[$key($storage)]))->map(static fn (Storage $storage): int => $storage->id)->all());
        $out = [];

        foreach ($this->forecasts->storages(array_values($storages->map(static fn (Storage $storage): int => $storage->id)->all()), $warned, $now) as $id => $forecast) {
            $storage = $storages->get($id);

            if (! $storage instanceof Storage) {
                continue;
            }

            $out[$key($storage)] = function () use ($storage, $forecast): AlertSignal {
                $grower = $this->growth->grower($storage, $forecast->perDayMb);

                return new AlertSignal(
                    team: $this->team($storage->team_id),
                    rule: AlertRule::DiskFilling,
                    subject: 'storage:'.$storage->public_id,
                    title: $grower instanceof DiskGrowerData ? "{$grower->name} will fill {$storage->name} {$forecast->when()}" : "{$storage->name} will be full {$forecast->when()}",
                    summary: trim($grower instanceof DiskGrowerData ? $forecast->sentence($storage->name).' '.$grower->sentence() : $forecast->sentence().' '.$this->usage->sentence($storage)).rtrim(' '.$this->suggestions->line($storage)),
                    severity: AlertSeverity::Warning,
                    href: route('storage.show', $storage, false),
                    server: $storage->owner,
                    facts: ['Growth' => DiskSize::text($forecast->perDayMb).' a day', 'Free' => DiskSize::text($forecast->freeMb)],
                );
            };
        }

        return $out;
    }
}
