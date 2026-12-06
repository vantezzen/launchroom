<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D137: firewall exceptions say where they came from (`origin`: added by
 * hand, or brought by a template), and a placement keeps the mesh ports of
 * its service's private ports next to its main one (`mesh_extra_ports`,
 * container port => mesh port, sticky like `mesh_port`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waf_exclusions', function (Blueprint $table): void {
            $table->string('origin', 16)->default('manual');
        });

        Schema::table('placements', function (Blueprint $table): void {
            $table->jsonb('mesh_extra_ports')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('waf_exclusions', function (Blueprint $table): void {
            $table->dropColumn('origin');
        });

        Schema::table('placements', function (Blueprint $table): void {
            $table->dropColumn('mesh_extra_ports');
        });
    }
};
