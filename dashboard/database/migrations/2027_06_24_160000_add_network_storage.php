<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Network storage launchroom mounts itself (D170, docs/03 §14.7). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storages', function (Blueprint $table): void {
            $table->string('host', 253)->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->string('export_path', 255)->nullable();
            $table->string('nfs_version', 3)->nullable();
            // What the server tried during its setup: extended attributes, locks.
            $table->json('checks')->nullable();
            $table->timestamp('public_confirmed_at')->nullable();
            $table->foreignId('public_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        DB::statement('ALTER TABLE storages DROP CONSTRAINT storages_kind_check');
        DB::statement("ALTER TABLE storages ADD CONSTRAINT storages_kind_check CHECK (kind IN ('disk', 'mount', 'nfs'))");
        DB::statement('CREATE UNIQUE INDEX storages_address_unique ON storages (team_id, host, port, export_path) WHERE removed_at IS NULL AND host IS NOT NULL');

        Schema::table('storage_servers', function (Blueprint $table): void {
            // How this server reaches it: one share can be mounted by the server
            // itself here and by launchroom there.
            $table->string('kind', 16)->nullable();
            // The address in use here. A name can give each server another one.
            $table->string('address', 45)->nullable();
            $table->timestamp('address_since')->nullable();
            $table->string('problem', 32)->nullable();
            // False until the server found the storage; only then it is declared there.
            $table->boolean('connected')->default(true);
            $table->foreignId('connect_task_id')->nullable()->constrained('daemon_tasks')->nullOnDelete();
            $table->string('connect_failure', 32)->nullable();
            $table->text('connect_message')->nullable();
        });

        DB::statement('UPDATE storage_servers SET kind = storages.kind FROM storages WHERE storages.id = storage_servers.storage_id');
        DB::statement('ALTER TABLE storage_servers ALTER COLUMN kind SET NOT NULL');

        Schema::create('storage_address_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('storage_id')->constrained()->cascadeOnDelete();
            // Looks for the storage at the new address first.
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('status', 16);
            $table->string('host', 253);
            $table->unsignedInteger('port');
            $table->string('export_path', 255);
            $table->string('nfs_version', 3);
            $table->foreignId('daemon_task_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('stopping_since')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('failure', 32)->nullable();
            $table->text('message')->nullable();
            $table->string('found_address', 45)->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['storage_id', 'id']);
            $table->index('daemon_task_id');
        });

        DB::statement("ALTER TABLE storage_address_changes ADD CONSTRAINT storage_address_changes_status_check CHECK (status IN ('checking', 'stopping', 'done', 'failed', 'cancelled'))");
        DB::statement("CREATE UNIQUE INDEX storage_address_changes_one_open ON storage_address_changes (storage_id) WHERE status IN ('checking', 'stopping')");
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_address_changes');

        Schema::table('storage_servers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('connect_task_id');
            $table->dropColumn(['kind', 'address', 'address_since', 'problem', 'connected', 'connect_failure', 'connect_message']);
        });

        DB::statement('DROP INDEX storages_address_unique');
        DB::statement('ALTER TABLE storages DROP CONSTRAINT storages_kind_check');
        DB::statement("ALTER TABLE storages ADD CONSTRAINT storages_kind_check CHECK (kind IN ('disk', 'mount'))");

        Schema::table('storages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('public_confirmed_by');
            $table->dropColumn(['host', 'port', 'export_path', 'nfs_version', 'checks', 'public_confirmed_at']);
        });
    }
};
