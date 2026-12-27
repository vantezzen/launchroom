<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data that changes its server without being copied (D170, docs/14 §13.8): a
 * disk that is attached to another server, and a service on storage both
 * servers see.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storage_servers', function (Blueprint $table): void {
            // Where the storage answers now, while this server still waits for `address`.
            $table->string('moved_to', 45)->nullable();
        });

        Schema::table('server_moves', function (Blueprint $table): void {
            $table->string('scope', 16)->default('server');
            // The server move that brings this disk along.
            $table->foreignId('parent_id')->nullable()->constrained('server_moves')->cascadeOnDelete();
            $table->foreignId('storage_id')->nullable()->constrained()->cascadeOnDelete();
            // The source's first desired state without the data. Set, it stays without it.
            $table->unsignedBigInteger('release_version')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('found_at')->nullable();
            $table->timestamp('returning_at')->nullable();
            $table->foreignId('storage_task_id')->nullable()->constrained('daemon_tasks')->nullOnDelete();
            // A person said that the source is off or the disk detached from it.
            $table->timestamp('takeover_confirmed_at')->nullable();
            $table->foreignId('takeover_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->index('storage_id');
            $table->index('parent_id');
        });

        DB::statement("ALTER TABLE server_moves ADD CONSTRAINT server_moves_scope_check CHECK (scope IN ('server', 'storage', 'service'))");
        DB::statement('DROP INDEX server_moves_one_per_source');
        DB::statement("CREATE UNIQUE INDEX server_moves_one_per_source ON server_moves (source_server_id) WHERE scope = 'server' AND status IN ('running', 'ready', 'cancelling')");
        DB::statement("CREATE UNIQUE INDEX server_moves_one_per_storage ON server_moves (storage_id) WHERE scope = 'storage' AND status IN ('running', 'ready', 'cancelling')");
        DB::statement('ALTER TABLE server_move_items DROP CONSTRAINT server_move_items_kind_check');
        DB::statement("ALTER TABLE server_move_items ADD CONSTRAINT server_move_items_kind_check CHECK (kind IN ('stateless', 'dump', 'files', 'in_place'))");

        // A copy of a disk has the same filesystem id, on another server.
        DB::statement('DROP INDEX storages_uuid_unique');
        DB::statement('CREATE UNIQUE INDEX storages_uuid_unique ON storages (uuid, COALESCE(owner_server_id, 0)) WHERE removed_at IS NULL AND uuid IS NOT NULL');

        Schema::create('volume_takeovers', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('volume_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_instance_id')->constrained()->cascadeOnDelete();
            $table->foreignId('storage_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_server_id')->constrained('servers')->cascadeOnDelete();
            $table->foreignId('server_move_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at');
            // The old server let go of the data, or it was removed.
            $table->timestamp('ended_at')->nullable();
            // The old server's workloads that used it: seen running again, both write.
            $table->jsonb('workloads')->default('[]');
            $table->timestamp('running_since')->nullable();
            // It still ran the database and launchroom stopped it there.
            $table->timestamp('stopped_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['volume_id', 'ended_at']);
            $table->index(['from_server_id', 'ended_at']);
        });

        DB::statement('CREATE UNIQUE INDEX volume_takeovers_one_open ON volume_takeovers (volume_id, from_server_id) WHERE ended_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('volume_takeovers');
        DB::statement('DROP INDEX storages_uuid_unique');
        DB::statement('CREATE UNIQUE INDEX storages_uuid_unique ON storages (uuid) WHERE removed_at IS NULL AND uuid IS NOT NULL');
        DB::statement("DELETE FROM server_moves WHERE scope <> 'server'");
        DB::statement('ALTER TABLE server_move_items DROP CONSTRAINT server_move_items_kind_check');
        DB::statement("ALTER TABLE server_move_items ADD CONSTRAINT server_move_items_kind_check CHECK (kind IN ('stateless', 'dump', 'files'))");
        DB::statement('DROP INDEX server_moves_one_per_storage');
        DB::statement('DROP INDEX server_moves_one_per_source');
        DB::statement("CREATE UNIQUE INDEX server_moves_one_per_source ON server_moves (source_server_id) WHERE status IN ('running', 'ready', 'cancelling')");
        DB::statement('ALTER TABLE server_moves DROP CONSTRAINT server_moves_scope_check');

        Schema::table('server_moves', function (Blueprint $table): void {
            foreach (['takeover_confirmed_by', 'storage_task_id', 'storage_id', 'parent_id'] as $column) {
                $table->dropConstrainedForeignId($column);
            }

            $table->dropColumn(['scope', 'release_version', 'released_at', 'found_at', 'returning_at', 'takeover_confirmed_at']);
        });

        Schema::table('storage_servers', function (Blueprint $table): void {
            $table->dropColumn('moved_to');
        });
    }
};
