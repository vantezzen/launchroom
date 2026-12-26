<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The live moment (D166, wave B): `services.from_template` names the
 * catalog template a service was added from, so a template going live in
 * an existing project gets "You're live" too. `deployments.live_moment_dismissed_at`:
 * someone closed "You're live" for this deployment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table): void {
            $table->string('from_template', 64)->nullable();
        });

        Schema::table('deployments', function (Blueprint $table): void {
            $table->timestampTz('live_moment_dismissed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropColumn('live_moment_dismissed_at');
        });

        Schema::table('services', function (Blueprint $table): void {
            $table->dropColumn('from_template');
        });
    }
};
