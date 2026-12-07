<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Side-by-side installs (D141): a server installed beside another
 * platform's proxy runs its edge in standby until the owner switches.
 * One row per such server; servers without a row listen on 80/443 as always.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_ingress_switches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 16)->default('standby');
            $table->string('platform', 16)->nullable();
            $table->string('last_error', 2048)->nullable();
            $table->timestamp('switch_started_at')->nullable();
            $table->timestamp('switched_at')->nullable();
            $table->timestamp('switched_back_at')->nullable();
            $table->timestamps();
        });

        DB::statement("ALTER TABLE server_ingress_switches ADD CONSTRAINT server_ingress_switches_status_check CHECK (status IN ('standby', 'switching', 'public'))");
        // The control-plane enrollment of `install.sh --side-by-side`: the
        // server it enrolls starts in standby.
        Schema::table('server_enrollments', function (Blueprint $table): void {
            $table->string('side_by_side', 16)->nullable();
        });

        DB::statement("ALTER TABLE server_ingress_switches ADD CONSTRAINT server_ingress_switches_platform_check CHECK (platform IS NULL OR platform IN ('dokploy', 'coolify', 'caprover', 'easypanel', 'other'))");
    }

    public function down(): void
    {
        Schema::table('server_enrollments', function (Blueprint $table): void {
            $table->dropColumn('side_by_side');
        });
        Schema::dropIfExists('server_ingress_switches');
    }
};
