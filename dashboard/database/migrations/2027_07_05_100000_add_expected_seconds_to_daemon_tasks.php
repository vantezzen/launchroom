<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How long a build will probably take, learned from the service's earlier
 * builds when the task is created. The lease query lets short builds pass
 * long ones by it. Null: not known (or not a build).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daemon_tasks', function (Blueprint $table): void {
            $table->unsignedInteger('expected_seconds')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('daemon_tasks', function (Blueprint $table): void {
            $table->dropColumn('expected_seconds');
        });
    }
};
