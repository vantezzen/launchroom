<?php

declare(strict_types=1);

namespace App\Services\Alerts\Conditions;

use App\Data\Alerts\AlertSignal;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertSeverity;
use App\Models\Moves\VolumeTakeover;
use App\Models\Storage\Storage;
use App\Services\Storage\StorageClaims;
use App\Services\Storage\StorageConflicts;
use App\Services\Storage\TakeoverWords;
use App\Support\Links;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;

/** Two servers see a disk that only one of them may use, or claim the same data on a shared one (D170). Nothing running is stopped. */
final readonly class StorageConflict extends AlertCondition
{
    public function rule(): AlertRule
    {
        return AlertRule::StorageConflict;
    }

    public function resolvedReason(): string
    {
        return 'Only one server uses it again.';
    }

    public function failing(array $rules, array $firing, CarbonImmutable $now): array
    {
        $storages = Storage::query()->current()->with('owner')->get()->keyBy('id');
        $out = [];

        foreach (StorageConflicts::of($storages) as $id => $others) {
            $storage = $storages->get($id);

            if (! $storage instanceof Storage) {
                continue;
            }

            $subject = "storage:{$storage->public_id}";
            $names = implode(' and ', array_filter([$storage->owner?->name, ...$others]));
            $out["{$storage->team_id}|{$subject}"] = fn (): AlertSignal => new AlertSignal(
                team: $this->team($storage->team_id),
                rule: AlertRule::StorageConflict,
                subject: $subject,
                title: "{$storage->name} is connected to two servers",
                summary: "{$names} both see this disk, and only one server may write to it. Disconnect it from the other one. Running services keep running, new ones can’t use it.",
                severity: AlertSeverity::Critical,
                href: route('storage.show', $storage, false),
                server: $storage->owner,
                facts: ['Servers' => $names],
            );
        }

        foreach (StorageClaims::conflicts() as $id => $servers) {
            $storage = $storages->get($id);

            if (! $storage instanceof Storage) {
                continue;
            }

            $subject = "storage:{$storage->public_id}";
            $names = implode(' and ', $servers);
            $out["{$storage->team_id}|{$subject}"] = fn (): AlertSignal => new AlertSignal(
                team: $this->team($storage->team_id),
                rule: AlertRule::StorageConflict,
                subject: $subject,
                title: "Two servers use the same data on {$storage->name}",
                summary: "{$names} both use the same data on {$storage->name}. Running services keep running. Stop the service on the server it doesn’t belong to.",
                severity: AlertSeverity::Critical,
                href: route('storage.show', $storage, false),
                facts: ['Servers' => $names],
            );
        }

        return [...$out, ...$this->takenOver()];
    }

    /**
     * Data someone had taken from a server that was not off after all.
     *
     * @return array<string, \Closure(): AlertSignal>
     */
    private function takenOver(): array
    {
        $out = [];
        $takeovers = VolumeTakeover::query()
            ->where(static fn (Builder $query) => $query
                ->where(static fn (Builder $stopped) => $stopped->whereNotNull('stopped_at')->whereNull('closed_at'))
                // A minute: launchroom stops it by itself once the server is back.
                ->orWhere(static fn (Builder $running) => $running->whereNull('ended_at')->where('running_since', '<=', now()->subMinute())))
            ->with(['from', 'volume.server', 'serviceInstance.service', 'serviceInstance.environment.project'])
            ->orderBy('id')
            ->get();

        foreach ($takeovers as $takeover) {
            $subject = "takeover:{$takeover->public_id}";
            $out["{$takeover->team_id}|{$subject}"] = fn (): AlertSignal => new AlertSignal(
                team: $this->team($takeover->team_id),
                rule: AlertRule::StorageConflict,
                subject: $subject,
                title: TakeoverWords::title($takeover),
                summary: TakeoverWords::text($takeover),
                severity: AlertSeverity::Critical,
                href: Links::serviceSettings($takeover->serviceInstance, 'volumes'),
                project: $takeover->serviceInstance->environment->project,
                environment: $takeover->serviceInstance->environment,
                serviceInstance: $takeover->serviceInstance,
                server: $takeover->from,
                facts: ['Service' => $takeover->serviceInstance->service->name, 'Server' => $takeover->from->name],
            );
        }

        return $out;
    }
}
