<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Request-path crons (D139): a run of a cron that requests a path on its app
| records the answer's status code, how long it took, the start of the
| answer (launchroomd's snippet, masked when shown) or why there was none.
| Run now of such a cron is a `cron_request` task its row points at.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cron_runs', function (Blueprint $table): void {
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->text('response_snippet')->nullable();
            $table->string('request_error', 256)->nullable();
            $table->foreignId('daemon_task_id')->nullable()->unique()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cron_runs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('daemon_task_id');
            $table->dropColumn(['http_status', 'duration_ms', 'response_snippet', 'request_error']);
        });
    }
};
