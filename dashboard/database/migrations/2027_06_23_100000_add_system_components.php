<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Usage of launchroom's own parts per host minute (D169, docs/15 §2.4):
 * `[{c: web_traffic, cpu: 1.6, mem: 240}]`, null for servers without daemon
 * feature `systemUsage`. Only "What runs here" reads it, for the newest
 * minute, so it stays on the 1-minute rows and is not rolled up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_metric_samples', function (Blueprint $table): void {
            $table->jsonb('components')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('server_metric_samples', function (Blueprint $table): void {
            $table->dropColumn('components');
        });
    }
};
