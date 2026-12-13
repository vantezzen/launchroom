<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a Bucket service keeps its files, per environment (D150, docs/14
 * §16): on this server (versitygw, no row) or at an S3-compatible provider
 * (one row per instance, keys sealed under the row's own data key). The
 * instance carries the provider while the files live there, so status,
 * canvas, deploys and backups know without another query.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_instances', function (Blueprint $table): void {
            $table->string('storage_provider', 16)->nullable();
        });

        Schema::create('bucket_backings', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_instance_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('provider', 16);
            $table->string('endpoint', 255);
            $table->string('region', 64);
            $table->boolean('path_style')->default(true);
            $table->boolean('allow_private_network')->default(false);
            $table->json('buckets');
            $table->string('access_key_hint', 8)->nullable();
            $table->string('status', 16);
            $table->boolean('previews_inherit')->default(false);
            $table->boolean('copy_files')->default(false);
            $table->json('copy_task_ids')->nullable();
            $table->json('copy_result')->nullable();
            $table->text('wrapped_dek')->nullable();
            $table->string('kek_id', 64)->nullable();
            $table->text('secret')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->string('error', 2048)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bucket_backings');

        Schema::table('service_instances', function (Blueprint $table): void {
            $table->dropColumn('storage_provider');
        });
    }
};
