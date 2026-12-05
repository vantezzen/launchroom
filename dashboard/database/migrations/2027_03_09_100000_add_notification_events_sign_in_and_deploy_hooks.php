<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Team settings, backups and notifications (D124):
 * - `alert_channels.events`: what a channel hears about besides alerts
 *   (`live`, `rolled_back`, `preview_ready`, docs/15 §3.5); deliveries of
 *   those name their deployment instead of an alert.
 * - `users.last_signed_in_at`: Members shows when each person last signed in.
 * - `deploy_hooks`: a URL that deploys one service in one environment
 *   (docs/16 §1.5). Only the SHA-256 of its secret is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_channels', function (Blueprint $table): void {
            $table->jsonb('events')->default('[]');
        });

        Schema::table('alert_deliveries', function (Blueprint $table): void {
            $table->foreignId('deployment_id')->nullable()->constrained()->cascadeOnDelete();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('last_signed_in_at')->nullable();
        });

        Schema::create('deploy_hooks', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 30)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_instance_id')->constrained()->cascadeOnDelete();
            // The robot that deploys (docs/16 §1.4): deployments and the audit log name it.
            $table->foreignId('robot_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->char('secret_hash', 64);
            $table->string('hint', 32);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestampsTz();
            $table->index(['team_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deploy_hooks');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('last_signed_in_at');
        });

        Schema::table('alert_deliveries', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('deployment_id');
        });

        Schema::table('alert_channels', function (Blueprint $table): void {
            $table->dropColumn('events');
        });
    }
};
