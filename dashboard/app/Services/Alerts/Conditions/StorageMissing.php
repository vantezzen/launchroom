<?php

declare(strict_types=1);

namespace App\Services\Alerts\Conditions;

use App\Data\Alerts\AlertSignal;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertSeverity;
use App\Enums\Storage\StorageStatus;
use App\Models\Storage\StorageServer;
use App\Support\Storage\StorageWords;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Eloquent\Builder;

/** A storage in use isn't usable on its server (D170): its services can't run. */
final readonly class StorageMissing extends AlertCondition
{
    /** Mounting after a restart takes a moment. */
    private const int GRACE_MINUTES = 2;

    public function rule(): AlertRule
    {
        return AlertRule::StorageMissing;
    }

    public function resolvedReason(): string
    {
        return 'The storage is back.';
    }

    public function failing(array $rules, array $firing, CarbonImmutable $now): array
    {
        $rows = StorageServer::query()
            ->whereIn('server_id', array_keys($this->activeServers()))
            ->whereNotNull('state')
            ->where('connected', true)
            ->where('state_since', '<=', $now->subMinutes(self::GRACE_MINUTES))
            ->whereHas('storage', static fn (Builder $storage) => $storage->where('status', StorageStatus::Ready->value))
            ->with(['storage', 'server'])
            ->get();
        $out = [];

        foreach ($rows as $row) {
            $server = $row->server;

            if ($row->state === null || $row->isReady()) {
                continue;
            }

            $storage = $row->storage;
            $state = $row->state;
            $subject = "storage:{$storage->public_id}:{$server->public_id}";
            $out["{$storage->team_id}|{$subject}"] = fn (): AlertSignal => new AlertSignal(
                team: $this->team($storage->team_id),
                rule: AlertRule::StorageMissing,
                subject: $subject,
                title: StorageWords::state($state, $storage->name, $server->name, $storage->isNetwork()) ?? $storage->name,
                summary: StorageWords::stateHint($state, $server->name, $storage->isNetwork()).($storage->isNetwork() ? '' : ' Services with data on it stay stopped until then.'),
                severity: AlertSeverity::Critical,
                href: route('storage.show', $storage, false),
                server: $server,
                facts: ['Storage' => $storage->name],
            );
        }

        return $out;
    }
}
