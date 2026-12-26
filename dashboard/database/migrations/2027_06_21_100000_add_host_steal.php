<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CPU steal and disk wait (D168, docs/15 §2.4): `steal_pct` (CPU time the
 * hypervisor gave to other guests, part of `cpu_pct`) and `iowait_pct`
 * (idle time with disk I/O outstanding, not part of `cpu_pct`) per host
 * minute, null for servers without daemon feature `hostSteal`. Rolled up
 * like `cpu_pct`. `servers.server_test_dismissed_at`: "Not now" on the
 * one-time offer to test a new server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_metric_samples', function (Blueprint $table): void {
            $table->double('steal_pct')->nullable();
            $table->double('iowait_pct')->nullable();
        });

        Schema::table('servers', function (Blueprint $table): void {
            $table->timestampTz('server_test_dismissed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn('server_test_dismissed_at');
        });

        Schema::table('server_metric_samples', function (Blueprint $table): void {
            $table->dropColumn(['steal_pct', 'iowait_pct']);
        });
    }
};
