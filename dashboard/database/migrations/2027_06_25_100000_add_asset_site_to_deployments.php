<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hashed assets served by the edge (D171): the id of the deployment's asset
 * folder (SHA-256 of "<image>\n<root>"), recorded at rollout. Null: only its
 * containers serve them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->string('asset_site', 64)->nullable();
            $table->index('asset_site');
        });
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropIndex(['asset_site']);
            $table->dropColumn('asset_site');
        });
    }
};
