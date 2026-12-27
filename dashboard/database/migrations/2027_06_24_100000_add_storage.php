<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Storage (D170, docs/07 "Storage"): extra disks and network shares service
 * data lives on, what each server sees of them, the moves between them and
 * the old copies a move leaves behind. A volume, retirement or copy without
 * a `storage_id` is on the server's own disk, as every existing one.
 * Foreign keys to storages and servers use NO ACTION: checked at the end of a
 * statement, so a team can still be deleted whole.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storages', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('name', 64);
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->string('filesystem', 32);
            $table->string('uuid', 36)->nullable();
            $table->string('source', 512)->nullable();
            $table->string('sharing', 16);
            $table->timestamp('shared_confirmed_at')->nullable();
            $table->foreignId('shared_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('owner_server_id')->nullable()->constrained('servers')->noActionOnDelete();
            $table->string('model', 128)->nullable();
            $table->string('serial', 128)->nullable();
            $table->timestamp('temporary_ack_at')->nullable();
            $table->foreignId('setup_task_id')->nullable()->constrained('daemon_tasks')->nullOnDelete();
            $table->foreignId('test_task_id')->nullable()->constrained('daemon_tasks')->nullOnDelete();
            $table->json('speed')->nullable();
            $table->timestamp('speed_tested_at')->nullable();
            $table->string('failure', 32)->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'status']);
            $table->index('owner_server_id');
        });

        DB::statement("ALTER TABLE storages ADD CONSTRAINT storages_status_check CHECK (status IN ('setting_up', 'failed', 'ready', 'detached', 'removed'))");
        DB::statement("ALTER TABLE storages ADD CONSTRAINT storages_kind_check CHECK (kind IN ('disk', 'mount'))");
        DB::statement('CREATE UNIQUE INDEX storages_team_name_unique ON storages (team_id, lower(name)) WHERE removed_at IS NULL');
        // One filesystem is one storage of this installation.
        DB::statement('CREATE UNIQUE INDEX storages_uuid_unique ON storages (uuid) WHERE removed_at IS NULL AND uuid IS NOT NULL');

        Schema::create('storage_servers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('storage_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('mount_point', 255)->nullable();
            $table->string('state', 16)->nullable();
            $table->timestamp('state_since')->nullable();
            $table->text('message')->nullable();
            $table->unsignedBigInteger('total_mb')->nullable();
            $table->unsignedBigInteger('free_mb')->nullable();
            $table->boolean('in_use')->default(false);
            $table->json('folders')->nullable();
            $table->timestamp('folders_measured_at')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->json('marker')->nullable();
            $table->timestamps();

            $table->unique(['storage_id', 'server_id']);
            $table->index('server_id');
        });

        Schema::table('servers', function (Blueprint $table): void {
            $table->string('storage_unavailable', 32)->nullable();
            $table->json('found_storages')->nullable();
        });

        Schema::table('volumes', function (Blueprint $table): void {
            $table->foreignId('storage_id')->nullable()->constrained()->noActionOnDelete();
            $table->string('docker_name', 64)->nullable()->unique();
        });

        Schema::table('volume_retirements', function (Blueprint $table): void {
            $table->foreignId('storage_id')->nullable()->constrained()->noActionOnDelete();
        });

        Schema::create('storage_moves', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_instance_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('to_storage_id')->nullable()->constrained('storages')->noActionOnDelete();
            $table->string('status', 16);
            $table->timestamp('cancel_requested_at')->nullable();
            $table->timestamp('stopping_since')->nullable();
            $table->timestamp('stopped_at')->nullable();
            $table->timestamp('switched_at')->nullable();
            // When this step began, for its time limits.
            $table->timestamp('step_since')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('failure', 32)->nullable();
            $table->text('message')->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['service_instance_id', 'id']);
            $table->index('status');
        });

        DB::statement("ALTER TABLE storage_moves ADD CONSTRAINT storage_moves_status_check CHECK (status IN ('copying', 'stopping', 'finishing', 'reverting', 'switching', 'unhealthy', 'going_back', 'succeeded', 'cancelled', 'failed', 'rolled_back'))");
        DB::statement("CREATE UNIQUE INDEX storage_moves_one_open ON storage_moves (service_instance_id) WHERE status IN ('copying', 'stopping', 'finishing', 'reverting', 'switching', 'unhealthy', 'going_back')");

        Schema::create('storage_move_volumes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('storage_move_id')->constrained()->cascadeOnDelete();
            $table->foreignId('volume_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_storage_id')->nullable()->constrained('storages')->noActionOnDelete();
            $table->string('from_name', 64);
            $table->string('to_name', 64);
            $table->foreignId('daemon_task_id')->nullable()->constrained()->nullOnDelete();
            $table->string('pass', 8);
            $table->unsignedSmallInteger('passes')->default(0);
            $table->unsignedSmallInteger('retries')->default(0);
            $table->unsignedSmallInteger('final_attempts')->default(0);
            $table->unsignedBigInteger('source_bytes')->nullable();
            $table->unsignedBigInteger('copied_bytes')->nullable();
            $table->unsignedBigInteger('total_bytes')->nullable();
            // The live copy is as close as it gets; the final pass does the rest.
            $table->timestamp('caught_up_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->unique(['storage_move_id', 'volume_id']);
            $table->index('daemon_task_id');
        });

        Schema::create('volume_copies', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('storage_id')->nullable()->constrained()->noActionOnDelete();
            $table->foreignId('volume_id')->nullable()->constrained()->nullOnDelete();
            $table->string('volume_public_id', 40);
            $table->string('service_public_id', 40);
            $table->string('environment_public_id', 40);
            $table->string('docker_name', 64);
            $table->string('label', 255);
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('reason', 16);
            $table->foreignId('storage_move_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 16);
            $table->timestamp('requested_at')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('deleted_at')->nullable();
            $table->text('message')->nullable();
            $table->timestamps();

            $table->unique(['server_id', 'docker_name']);
            $table->index(['server_id', 'status']);
            $table->index('volume_id');
            $table->index('volume_public_id');
        });

        DB::statement("ALTER TABLE volume_copies ADD CONSTRAINT volume_copies_status_check CHECK (status IN ('kept', 'requested', 'deleted'))");

        Schema::table('backup_runs', function (Blueprint $table): void {
            $table->unsignedBigInteger('live_bytes')->nullable();
        });

        Schema::table('restore_runs', function (Blueprint $table): void {
            $table->foreignId('storage_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('storage_chosen')->default(false);
        });

        // Usage of each extra disk per 10 minutes, for its forecast.
        Schema::create('storage_usage_samples', function (Blueprint $table): void {
            $table->foreignId('storage_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('at');
            $table->unsignedBigInteger('used_mb');
            $table->unsignedBigInteger('total_mb');

            $table->primary(['storage_id', 'at']);
            $table->index('at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_usage_samples');
        Schema::table('restore_runs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('storage_id');
            $table->dropColumn('storage_chosen');
        });
        Schema::table('backup_runs', function (Blueprint $table): void {
            $table->dropColumn('live_bytes');
        });
        Schema::dropIfExists('volume_copies');
        Schema::dropIfExists('storage_move_volumes');
        Schema::dropIfExists('storage_moves');
        Schema::table('volume_retirements', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('storage_id');
        });
        Schema::table('volumes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('storage_id');
            $table->dropColumn('docker_name');
        });
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['storage_unavailable', 'found_storages']);
        });
        Schema::dropIfExists('storage_servers');
        Schema::dropIfExists('storages');
    }
};
