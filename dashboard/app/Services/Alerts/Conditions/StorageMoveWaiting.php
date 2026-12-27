<?php

declare(strict_types=1);

namespace App\Services\Alerts\Conditions;

use App\Data\Alerts\AlertSignal;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertSeverity;
use App\Enums\Storage\StorageMoveStatus;
use App\Models\Storage\StorageMove;
use App\Support\Links;
use App\Support\Storage\StorageWords;
use Carbon\CarbonImmutable;

/** A move to another storage would stop its service for longer than someone agreed to, so it asks (D170). */
final readonly class StorageMoveWaiting extends AlertCondition
{
    public function rule(): AlertRule
    {
        return AlertRule::StorageMoveWaiting;
    }

    public function resolvedReason(): string
    {
        return 'The move was approved or cancelled.';
    }

    public function failing(array $rules, array $firing, CarbonImmutable $now): array
    {
        $moves = StorageMove::query()
            ->where('status', StorageMoveStatus::Waiting->value)
            ->whereNull('cancel_requested_at')
            ->with(['serviceInstance.service', 'serviceInstance.environment.project', 'server', 'toStorage'])
            ->get();
        $out = [];

        foreach ($moves as $move) {
            $subject = "storage_move:{$move->public_id}";
            $service = $move->serviceInstance->service->name;
            $to = $move->toStorage->name ?? "{$move->server->name}’s built-in disk";
            $out["{$move->team_id}|{$subject}"] = fn (): AlertSignal => new AlertSignal(
                team: $this->team($move->team_id),
                rule: AlertRule::StorageMoveWaiting,
                subject: $subject,
                title: "Moving {$service} needs approval",
                summary: "{$service} would be down for ".StorageWords::about($move->estimated_downtime_seconds ?? 0)." while its last changes are copied to {$to}. That is longer than expected, so it keeps running until you decide.",
                severity: AlertSeverity::Warning,
                href: Links::serviceSettings($move->serviceInstance, 'volumes'),
                project: $move->serviceInstance->environment->project,
                environment: $move->serviceInstance->environment,
                serviceInstance: $move->serviceInstance,
                server: $move->server,
                facts: ['Service' => $service, 'To' => $to],
            );
        }

        return $out;
    }
}
