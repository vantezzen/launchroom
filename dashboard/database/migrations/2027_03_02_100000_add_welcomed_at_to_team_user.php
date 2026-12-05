<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The one-time "Welcome to <team>" card on Projects (D117, U26): when the
 * member dismissed it. Members who joined before it existed never see it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_user', function (Blueprint $table): void {
            $table->timestampTz('welcomed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('team_user', function (Blueprint $table): void {
            $table->dropColumn('welcomed_at');
        });
    }
};
