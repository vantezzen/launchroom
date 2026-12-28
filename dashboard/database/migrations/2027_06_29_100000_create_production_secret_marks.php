<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which secret values production uses or used (D182): a keyed MAC per value,
 * so a copy of one is recognized wherever it ends up. Values from before this
 * table are marked when a project is first asked
 * (`production_secrets_marked_at`, ProductionSecretMarks).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_secret_marks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->char('mac', 64);
            $table->unique(['project_id', 'mac']);
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->timestampTz('production_secrets_marked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('production_secrets_marked_at');
        });
        Schema::dropIfExists('production_secret_marks');
    }
};
