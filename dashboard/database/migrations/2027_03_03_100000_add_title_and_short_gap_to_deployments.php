<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deploys and failures (D118): a deployment's title from what changed
 * ("GREETING added", "First deploy"), and the one-off short gap a person
 * allowed for it (the old copy stops before the new one starts, docs/04 §8).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->string('title', 200)->nullable();
            $table->boolean('short_gap')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropColumn(['title', 'short_gap']);
        });
    }
};
