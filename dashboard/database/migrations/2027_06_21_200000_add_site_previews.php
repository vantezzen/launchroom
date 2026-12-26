<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Site previews (D166, docs/08 §13, docs/09 R63): one row per deployment
 * that went live on a public domain. `source` is what the picture is: a
 * capture of the page, its og:image, or only its icon and title (null:
 * nothing found). `finished_at` null while the capture or the fallback
 * still runs. Files live on the private disk under
 * site-previews/<deployment public id>/. `instance_settings.site_previews`:
 * Settings → System → Site previews (default on).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_previews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('deployment_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('host', 253);
            $table->string('source', 16)->nullable();
            $table->foreignId('capture_task_id')->nullable()->constrained('daemon_tasks')->nullOnDelete();
            $table->string('skip_reason', 32)->nullable();
            $table->string('image_path', 255)->nullable();
            $table->string('image_type', 8)->nullable();
            $table->string('image_version', 64)->nullable();
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->string('icon_path', 255)->nullable();
            $table->string('icon_type', 8)->nullable();
            $table->string('icon_version', 64)->nullable();
            $table->string('title', 200)->nullable();
            $table->string('final_url', 2048)->nullable();
            $table->timestampTz('requested_at');
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
            $table->index(['team_id', 'id']);
        });

        Schema::table('instance_settings', function (Blueprint $table): void {
            $table->boolean('site_previews')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('instance_settings', function (Blueprint $table): void {
            $table->dropColumn('site_previews');
        });

        Schema::dropIfExists('site_previews');
    }
};
