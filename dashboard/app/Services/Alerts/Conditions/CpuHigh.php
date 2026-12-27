<?php

declare(strict_types=1);

namespace App\Services\Alerts\Conditions;

use App\Enums\Alerts\AlertRule;
use App\Models\Server;
use App\Support\Metrics\Cast;

final readonly class CpuHigh extends ServerLoad
{
    public function rule(): AlertRule
    {
        return AlertRule::CpuHigh;
    }

    public function resolvedReason(): string
    {
        return 'CPU is back to normal.';
    }

    /**
     * The server's own load: busy CPU without steal (D168). CPU that other
     * customers of the host take isn't something "what uses it" on the
     * server page can show; the sustained-steal notice covers it.
     */
    protected function value(object $sample): ?float
    {
        $cpu = Cast::float($sample->cpu_pct ?? null);

        return $cpu === null ? null : max(0.0, $cpu - (Cast::float($sample->steal_pct ?? null) ?? 0.0));
    }

    protected function measure(): string
    {
        return 'CPU';
    }

    protected function title(Server $server): string
    {
        return "High CPU usage on {$server->name}";
    }
}
