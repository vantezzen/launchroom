<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Public entry for servers behind NAT (D151, docs/05 §4.4).
 *
 * servers: `behind_nat` from Report.host.publicAddresses.behindNat; the
 * dashboard's signed check of the server's public IPv4 on port 80
 * (`public_reachable`, null until checked); `public_entry` for a server
 * added with "Put a public server in front" (checking → moved, or
 * unreachable while its ports are closed).
 *
 * server_enrollments: `public_entry` (the wizard's "Public server in
 * front") and `shared_edge` (an instance owner adds it in front of the
 * control plane: it shares the certificate storage from the start).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->boolean('behind_nat')->nullable();
            $table->boolean('public_reachable')->nullable();
            $table->timestamp('public_reach_checked_at')->nullable();
            $table->string('public_reach_error', 255)->nullable();
            $table->string('public_entry', 16)->nullable();
            $table->timestamp('public_entry_moved_at')->nullable();
        });

        DB::statement("ALTER TABLE servers ADD CONSTRAINT servers_public_entry_check CHECK (public_entry IS NULL OR public_entry IN ('checking', 'unreachable', 'moved'))");

        Schema::table('server_enrollments', function (Blueprint $table): void {
            $table->boolean('public_entry')->default(false);
            $table->boolean('shared_edge')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('server_enrollments', function (Blueprint $table): void {
            $table->dropColumn(['public_entry', 'shared_edge']);
        });
        DB::statement('ALTER TABLE servers DROP CONSTRAINT IF EXISTS servers_public_entry_check');
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['behind_nat', 'public_reachable', 'public_reach_checked_at', 'public_reach_error', 'public_entry', 'public_entry_moved_at']);
        });
    }
};
