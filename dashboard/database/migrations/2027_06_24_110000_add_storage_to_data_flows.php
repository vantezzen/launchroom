<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Restores and server moves that put data on another storage, and how long a move stops a service (D170, docs/14 §19). */
    public function up(): void
    {
        Schema::table('storage_moves', function (Blueprint $table): void {
            // What the dialog said, or the longer time someone agreed to.
            $table->unsignedInteger('accepted_downtime_seconds')->nullable();
            // From the last pass of every volume while the service ran.
            $table->unsignedInteger('estimated_downtime_seconds')->nullable();
            $table->timestampTz('downtime_confirmed_at')->nullable();
            $table->foreignId('downtime_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        $this->moveStatuses("'copying', 'waiting', 'stopping', 'finishing', 'reverting', 'switching', 'unhealthy', 'going_back'");

        Schema::table('storage_move_volumes', function (Blueprint $table): void {
            $table->bigInteger('pass_copied_bytes')->nullable();
            $table->bigInteger('pass_duration_ms')->nullable();
        });

        Schema::table('restore_runs', function (Blueprint $table): void {
            // What the restore writes, as planned when it started.
            $table->bigInteger('expected_bytes')->nullable();
            // Another storage than the data is on: `own` or a storage's public id.
            $table->string('storage_choice', 40)->nullable();
            // Where the data was before the restore put it elsewhere.
            $table->string('from_name', 63)->nullable();
            $table->foreignId('from_storage_id')->nullable()->constrained('storages')->nullOnDelete();
            $table->timestampTz('switched_at')->nullable();
            // The desired state that has the new location.
            $table->unsignedBigInteger('switched_version')->nullable();
        });

        DB::statement('ALTER TABLE backup_verifications DROP CONSTRAINT backup_verifications_status_check');
        DB::statement("ALTER TABLE backup_verifications ADD CONSTRAINT backup_verifications_status_check CHECK (status IN ('pending', 'running', 'passed', 'failed', 'skipped'))");

        Schema::table('server_move_items', function (Blueprint $table): void {
            // Where each volume goes, and where it was.
            $table->jsonb('places')->nullable();
        });

        // Data a restored dashboard doesn't know: which one is current (contract §5.5).
        Schema::create('volume_doubts', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('volume_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('storage_id')->nullable()->constrained()->nullOnDelete();
            $table->string('docker_name', 63);
            $table->bigInteger('size_bytes')->nullable();
            $table->timestampsTz();
            $table->unique(['volume_id', 'server_id', 'docker_name']);
        });
    }

    private function moveStatuses(string $open): void
    {
        DB::statement('DROP INDEX storage_moves_one_open');
        DB::statement('ALTER TABLE storage_moves DROP CONSTRAINT storage_moves_status_check');
        DB::statement("ALTER TABLE storage_moves ADD CONSTRAINT storage_moves_status_check CHECK (status IN ({$open}, 'succeeded', 'cancelled', 'failed', 'rolled_back'))");
        DB::statement("CREATE UNIQUE INDEX storage_moves_one_open ON storage_moves (service_instance_id) WHERE status IN ({$open})");
    }

    public function down(): void
    {
        Schema::dropIfExists('volume_doubts');
        DB::table('backup_verifications')->where('status', 'skipped')->delete();
        DB::statement('ALTER TABLE backup_verifications DROP CONSTRAINT backup_verifications_status_check');
        DB::statement("ALTER TABLE backup_verifications ADD CONSTRAINT backup_verifications_status_check CHECK (status IN ('pending', 'running', 'passed', 'failed'))");
        Schema::table('server_move_items', function (Blueprint $table): void {
            $table->dropColumn('places');
        });
        Schema::table('restore_runs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('from_storage_id');
            $table->dropColumn(['expected_bytes', 'storage_choice', 'from_name', 'switched_at', 'switched_version']);
        });
        Schema::table('storage_move_volumes', function (Blueprint $table): void {
            $table->dropColumn(['pass_copied_bytes', 'pass_duration_ms']);
        });
        $this->moveStatuses("'copying', 'stopping', 'finishing', 'reverting', 'switching', 'unhealthy', 'going_back'");
        Schema::table('storage_moves', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('downtime_confirmed_by');
            $table->dropColumn(['accepted_downtime_seconds', 'estimated_downtime_seconds', 'downtime_confirmed_at']);
        });
    }
};
