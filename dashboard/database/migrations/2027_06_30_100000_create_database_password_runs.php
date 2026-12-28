<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Password changes of managed databases (D180, docs/14 §20): one row per
 * change. A finished one keeps the password that no longer works, encrypted,
 * so a rollback to a deployment that carries it gets the current one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('database_password_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_instance_id')->constrained()->cascadeOnDelete();
            $table->string('engine', 16);
            $table->string('status', 16);
            $table->boolean('restoring')->default(false);
            $table->text('passwords')->nullable();
            $table->jsonb('services');
            $table->foreignId('task_id')->nullable()->constrained('daemon_tasks')->nullOnDelete();
            $table->unsignedSmallInteger('task_attempts')->default(0);
            $table->foreignId('database_deployment_id')->nullable()->constrained('deployments')->nullOnDelete();
            $table->boolean('database_retried')->default(false);
            $table->timestamp('switched_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('error', 2048)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['service_instance_id', 'id']);
        });

        DB::statement("ALTER TABLE database_password_runs ADD CONSTRAINT database_password_runs_status_check CHECK (status IN ('changing', 'restarting', 'finishing', 'attention', 'succeeded', 'put_back', 'failed'))");
        // One change of a database at a time.
        DB::statement("CREATE UNIQUE INDEX database_password_runs_one_open ON database_password_runs (service_instance_id) WHERE status IN ('changing', 'restarting', 'finishing', 'attention')");
    }

    public function down(): void
    {
        Schema::dropIfExists('database_password_runs');
    }
};
