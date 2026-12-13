<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Major version upgrades of managed databases (D148, docs/14 §15): one run
 * per upgrade, the new version's volume pending until the switch, and the
 * major version an instance's data runs on when it differs from its
 * service's (the other environments keep theirs).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_instances', function (Blueprint $table): void {
            $table->string('database_version', 16)->nullable();
        });

        Schema::table('volumes', function (Blueprint $table): void {
            $table->timestamp('pending_at')->nullable();
        });
        // An upgrade's new volume may have the old one's mount path until the switch.
        DB::statement('DROP INDEX IF EXISTS volumes_instance_mount_path_current_unique');
        DB::statement('CREATE UNIQUE INDEX volumes_instance_mount_path_current_unique ON volumes (service_instance_id, mount_path) WHERE removed_at IS NULL AND pending_at IS NULL');

        Schema::create('database_upgrade_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_instance_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->nullable()->constrained()->nullOnDelete();
            $table->string('engine', 16);
            $table->string('flavour', 16)->nullable();
            $table->string('from_version', 16);
            $table->string('to_version', 16);
            $table->string('status', 16);
            $table->string('old_volume_public_id', 40);
            $table->string('old_volume_mount_path', 255);
            $table->foreignId('new_volume_id')->nullable()->constrained('volumes')->nullOnDelete();
            $table->foreignId('old_deployment_id')->nullable()->constrained('deployments')->nullOnDelete();
            $table->foreignId('target_deployment_id')->nullable()->constrained('deployments')->nullOnDelete();
            $table->foreignId('rollback_deployment_id')->nullable()->constrained('deployments')->nullOnDelete();
            $table->foreignId('copy_task_id')->nullable()->constrained('daemon_tasks')->nullOnDelete();
            $table->json('safety_run_ids')->nullable();
            $table->string('safety_snapshot_id', 64)->nullable();
            $table->string('safety_note', 255)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedInteger('estimate_seconds')->nullable();
            $table->json('result')->nullable();
            $table->timestamp('backed_up_at')->nullable();
            $table->timestamp('target_ready_at')->nullable();
            $table->timestamp('holding_since')->nullable();
            $table->timestamp('copy_started_at')->nullable();
            $table->timestamp('copied_at')->nullable();
            $table->timestamp('old_stopping_since')->nullable();
            $table->timestamp('switched_at')->nullable();
            $table->timestamp('retain_until')->nullable();
            $table->timestamp('rolled_back_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('error', 2048)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['service_instance_id', 'id']);
            $table->index(['status', 'retain_until']);
        });

        DB::statement("ALTER TABLE database_upgrade_runs ADD CONSTRAINT database_upgrade_runs_status_check CHECK (status IN ('preparing', 'holding', 'copying', 'switching', 'succeeded', 'rolling_back', 'rolled_back', 'completed', 'failed', 'cancelled'))");
        DB::statement("ALTER TABLE database_upgrade_runs ADD CONSTRAINT database_upgrade_runs_engine_check CHECK (engine IN ('postgres', 'mysql', 'mariadb'))");
        // One upgrade of an instance at a time, including its roll back window.
        DB::statement("CREATE UNIQUE INDEX database_upgrade_runs_one_open ON database_upgrade_runs (service_instance_id) WHERE status IN ('preparing', 'holding', 'copying', 'switching', 'succeeded', 'rolling_back')");
    }

    public function down(): void
    {
        Schema::dropIfExists('database_upgrade_runs');

        DB::statement('DROP INDEX IF EXISTS volumes_instance_mount_path_current_unique');
        DB::statement('DELETE FROM volumes WHERE pending_at IS NOT NULL');
        Schema::table('volumes', function (Blueprint $table): void {
            $table->dropColumn('pending_at');
        });
        DB::statement('CREATE UNIQUE INDEX volumes_instance_mount_path_current_unique ON volumes (service_instance_id, mount_path) WHERE removed_at IS NULL');

        Schema::table('service_instances', function (Blueprint $table): void {
            $table->dropColumn('database_version');
        });
    }
};
