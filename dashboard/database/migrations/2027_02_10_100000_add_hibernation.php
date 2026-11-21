<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hibernation (D115, docs/24 §14): a service's mode and idle time, the
 * scheduler confirmation and the dismissed recommendation; a preview's
 * opt-out and the project's preview defaults; the groups' runtime state and
 * events as launchroomd reports them; start-to-ready samples per instance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_instances', function (Blueprint $table): void {
            $table->string('hibernation_mode', 16)->nullable();
            $table->unsignedSmallInteger('hibernation_idle_minutes')->nullable();
            $table->timestamp('hibernation_scheduler_ack_at')->nullable();
            $table->foreignId('hibernation_scheduler_ack_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('hibernation_scheduler_ack')->nullable();
            $table->timestamp('hibernation_recommendation_dismissed_at')->nullable();
        });
        DB::statement("ALTER TABLE service_instances ADD CONSTRAINT service_instances_hibernation_mode_check CHECK (hibernation_mode IS NULL OR hibernation_mode IN ('off', 'wake_screen', 'hold'))");

        Schema::table('environments', function (Blueprint $table): void {
            $table->string('hibernation', 16)->nullable();
        });
        DB::statement("ALTER TABLE environments ADD CONSTRAINT environments_hibernation_check CHECK (hibernation IS NULL OR hibernation = 'off')");

        Schema::table('preview_settings', function (Blueprint $table): void {
            $table->boolean('hibernation_enabled')->default(true);
            $table->unsignedSmallInteger('hibernation_idle_minutes')->default(30);
            $table->string('hibernation_mode', 16)->default('wake_screen');
        });
        DB::statement("ALTER TABLE preview_settings ADD CONSTRAINT preview_settings_hibernation_mode_check CHECK (hibernation_mode IN ('wake_screen', 'hold'))");

        Schema::create('hibernation_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('key', 40);
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_instance_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('state', 16);
            $table->timestamp('since');
            $table->boolean('partial')->default(false);
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('hibernates_at')->nullable();
            $table->string('hold', 24)->nullable();
            $table->unsignedInteger('freed_mb')->default(0);
            $table->jsonb('last_wake')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['server_id', 'key']);
            $table->index('environment_id');
            $table->index('service_instance_id');
        });
        DB::statement("ALTER TABLE hibernation_groups ADD CONSTRAINT hibernation_groups_state_check CHECK (state IN ('awake', 'hibernating', 'asleep', 'waking'))");

        Schema::create('hibernation_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('seq');
            $table->string('key', 40);
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_instance_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('trigger', 16);
            $table->timestamp('at');
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedInteger('freed_mb')->nullable();
            $table->unsignedInteger('need_mb')->nullable();
            $table->unsignedInteger('available_mb')->nullable();
            $table->string('workload_id', 40)->nullable();
            $table->string('message', 1024)->nullable();

            $table->unique(['server_id', 'seq']);
            $table->index(['environment_id', 'at']);
            $table->index(['service_instance_id', 'at']);
            $table->index('at');
        });
        DB::statement("ALTER TABLE hibernation_events ADD CONSTRAINT hibernation_events_kind_check CHECK (kind IN ('hibernated', 'woke', 'wake_refused', 'wake_failed'))");

        Schema::create('workload_start_samples', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_instance_id')->constrained()->cascadeOnDelete();
            $table->string('workload_id', 40);
            $table->timestamp('started_at');
            $table->unsignedInteger('ready_ms');
            $table->string('source', 16);

            $table->unique(['workload_id', 'started_at']);
            $table->index(['service_instance_id', 'started_at']);
        });
        DB::statement("ALTER TABLE workload_start_samples ADD CONSTRAINT workload_start_samples_source_check CHECK (source IN ('deploy', 'restart', 'wake'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('workload_start_samples');
        Schema::dropIfExists('hibernation_events');
        Schema::dropIfExists('hibernation_groups');

        Schema::table('preview_settings', function (Blueprint $table): void {
            $table->dropColumn(['hibernation_enabled', 'hibernation_idle_minutes', 'hibernation_mode']);
        });

        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn('hibernation');
        });

        Schema::table('service_instances', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('hibernation_scheduler_ack_by_id');
            $table->dropColumn(['hibernation_mode', 'hibernation_idle_minutes', 'hibernation_scheduler_ack_at', 'hibernation_scheduler_ack', 'hibernation_recommendation_dismissed_at']);
        });
    }
};
