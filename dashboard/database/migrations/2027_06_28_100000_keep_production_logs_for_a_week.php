<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Production keeps runtime logs for 7 days instead of 1, within the same 256
 * MB (D178). Existing production environments get it when nobody chose their
 * retention: every change is audited with `runtimeLogDays` (UpdateRuntimeLogRetention)
 * and audit events are never deleted, so 1 day and 256 MB without one is the
 * old default. A chosen value, 1 day included, and "off" stay.
 */
return new class extends Migration
{
    public const int MAX_MB = 256;

    public function up(): void
    {
        $this->change(1, 7);
    }

    public function down(): void
    {
        $this->change(7, 1);
    }

    private function change(int $from, int $to): void
    {
        DB::table('environments')
            ->where('kind', 'production')
            ->where('runtime_log_retention_days', $from)
            ->where('runtime_log_max_mb', self::MAX_MB)
            ->whereNotExists(static fn (Builder $q) => $q->from('audit_events')
                ->where('action', 'environment.updated')
                ->where('subject_type', 'environment')
                ->whereColumn('subject_id', 'environments.public_id')
                ->whereRaw("jsonb_exists(meta, 'runtimeLogDays')"))
            ->update(['runtime_log_retention_days' => $to]);
    }
};
