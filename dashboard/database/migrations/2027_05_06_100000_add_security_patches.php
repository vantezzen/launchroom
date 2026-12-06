<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Automatic security fixes (D140, docs/22 §5.7): one row per package a
| build-time patch updates in a service instance (from the version the live
| image runs to the fixed one), with its outcome. The security center reads
| them to say "Fixing automatically" and "Fixed for you" instead of asking
| people to act; the build side writes them. `security_updates` is the
| per-service switch for those patches. Existing findings get the new levels
| from the hourly re-evaluation (launchroom:security:backfill); dismissed
| findings stay dismissed.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_patches', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 30)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_instance_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deployment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ecosystem', 16);
            $table->string('name', 256);
            $table->string('from_version', 128);
            $table->string('to_version', 128);
            $table->string('lockfile', 1024)->nullable();
            $table->string('status', 16)->default('pending');
            $table->string('failure', 500)->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('notified_at')->nullable();
            $table->timestampsTz();
            $table->index(['team_id', 'status', 'finished_at']);
            $table->index(['service_instance_id', 'ecosystem', 'name', 'from_version']);
        });

        DB::statement("ALTER TABLE security_patches ADD CONSTRAINT security_patches_status_check CHECK (status IN ('pending', 'deployed', 'failed'))");

        Schema::table('service_instances', function (Blueprint $table): void {
            $table->boolean('security_updates')->default(true);
        });

        // Whether an automatic fix handles the finding (AutoFixState) and since
        // when launchroom has expected one without an attempt (rule A9).
        Schema::table('security_findings', function (Blueprint $table): void {
            $table->string('auto_fix', 16)->nullable();
            $table->timestampTz('auto_fix_since')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('security_findings', function (Blueprint $table): void {
            $table->dropColumn(['auto_fix', 'auto_fix_since']);
        });

        Schema::table('service_instances', function (Blueprint $table): void {
            $table->dropColumn('security_updates');
        });

        Schema::dropIfExists('security_patches');
    }
};
