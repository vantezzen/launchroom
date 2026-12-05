<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The import run engine (D134, docs/25 §6.2):
 *
 * - import_run_items.daemon_task_id: the task the item's step waits for
 *   (db_import inspect or import); a retry or restart finds it again
 *   instead of creating a second one.
 * - import_run_items.state: ids and facts a step recorded besides the
 *   typed id columns (the created services by blueprint key, the
 *   environment of an environment item, the server a copy runs on, the
 *   counts the reach step read). Ids and counts only, never a value.
 * - import_run_items.resume_at: the item waits (a server's copy slot, a
 *   rate limit) until then.
 * - import_runs.advanced_at / resumed_from: when the engine last moved the
 *   run, and the last time before a gap (a restart), shown as "Picked up
 *   where it stopped at …".
 * - alert_deliveries.import_run_id: import news a channel subscribed to
 *   (`import_finished`, `import_needs_you`) names the run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_run_items', function (Blueprint $table): void {
            $table->foreignId('daemon_task_id')->nullable()->constrained('daemon_tasks')->nullOnDelete();
            $table->jsonb('state')->default('{}');
            $table->timestamp('resume_at')->nullable();
        });

        Schema::table('import_runs', function (Blueprint $table): void {
            $table->timestamp('advanced_at')->nullable();
            $table->timestamp('resumed_from')->nullable();
        });

        Schema::table('alert_deliveries', function (Blueprint $table): void {
            $table->foreignId('import_run_id')->nullable()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('alert_deliveries', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('import_run_id');
        });

        Schema::table('import_runs', function (Blueprint $table): void {
            $table->dropColumn(['advanced_at', 'resumed_from']);
        });

        Schema::table('import_run_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('daemon_task_id');
            $table->dropColumn(['state', 'resume_at']);
        });
    }
};
