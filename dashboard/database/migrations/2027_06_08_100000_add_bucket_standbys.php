<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A standby copy of a Bucket service on another server (D160, docs/14 §17):
 * one row per instance. The copy mounts the bucket's own volume id on its
 * server (the same Docker volume name there), so no volume row exists for
 * it; the primary's server keeps it in sync (NodeState.bucketMirrors) and
 * reports how far behind it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bucket_standbys', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_instance_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('workload_id', 40)->unique();
            $table->unsignedInteger('mesh_port')->nullable();
            $table->string('status', 16);
            $table->boolean('reclaim')->default(false);
            $table->unsignedBigInteger('approved_deletes')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('last_pass_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->unsignedBigInteger('objects')->default(0);
            $table->unsignedBigInteger('bytes')->default(0);
            $table->unsignedBigInteger('objects_behind')->default(0);
            $table->unsignedBigInteger('bytes_behind')->default(0);
            $table->unsignedBigInteger('pending_deletes')->default(0);
            $table->timestamp('guard_since')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('error_since')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->timestamp('failed_over_at')->nullable();
            $table->foreignId('failed_over_from_server_id')->nullable()->constrained('servers')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['server_id', 'mesh_port']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bucket_standbys');
    }
};
