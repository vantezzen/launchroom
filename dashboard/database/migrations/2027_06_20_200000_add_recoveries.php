<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recovery stories (D167, docs/08 §26): a live container that stopped
 * responding or crashed and was running again after a restart, kept as one
 * finished story. Built from launchroomd's workload events; rows that never
 * become a story (healed without a restart, crash loops) are dropped or
 * stay `relapsed`. Kept 30 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recoveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_instance_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deployment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('workload_id', 40);
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->string('cause', 200)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('restarted_at')->nullable();
            $table->timestamp('recovered_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['server_id', 'workload_id', 'status']);
            $table->index(['team_id', 'status', 'recovered_at']);
            $table->index(['environment_id', 'recovered_at']);
        });
        DB::statement("ALTER TABLE recoveries ADD CONSTRAINT recoveries_kind_check CHECK (kind IN ('unresponsive', 'crashed'))");
        DB::statement("ALTER TABLE recoveries ADD CONSTRAINT recoveries_status_check CHECK (status IN ('watching', 'restarting', 'recovered', 'relapsed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('recoveries');
    }
};
