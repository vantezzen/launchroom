<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A replay of archived changes is tried again after a network error or a
 * restart (D176, docs/14 §9.14).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restore_runs', function (Blueprint $table): void {
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('retry_at')->nullable();
            $table->boolean('archive_unusable')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('restore_runs', function (Blueprint $table): void {
            $table->dropColumn(['attempts', 'retry_at', 'archive_unusable']);
        });
    }
};
