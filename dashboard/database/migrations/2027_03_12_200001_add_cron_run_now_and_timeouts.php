<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Cron Run now and run timeouts (D131): a run started from the dashboard is a
| one-off command run (D105) that its cron's history links to (no workload:
| it runs in its own container); a scheduled run launchroomd stopped after
| ScheduleSpec.timeoutSeconds is marked timed out.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cron_runs', function (Blueprint $table): void {
            $table->string('workload_id', 40)->nullable()->change();
            $table->foreignId('command_run_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->boolean('timed_out')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('cron_runs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('command_run_id');
            $table->dropColumn('timed_out');
        });
    }
};
