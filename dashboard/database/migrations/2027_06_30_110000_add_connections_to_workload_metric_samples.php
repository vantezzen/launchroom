<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Open and allowed connections of managed Postgres, MySQL and MariaDB
 * databases (D180, docs/15 §1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workload_metric_samples', function (Blueprint $table): void {
            $table->unsignedInteger('connections')->nullable();
            $table->unsignedInteger('max_connections')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workload_metric_samples', function (Blueprint $table): void {
            $table->dropColumn(['connections', 'max_connections']);
        });
    }
};
