<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Static sites served by the edge (D149): a deployment the edge serves from
 * its build's files records the site id at rollout (`static_site`, the
 * SHA-256 of "<image>\n<root>"; null: it runs as a container), and every
 * server keeps its latest report of its sites (`static_sites`, keyed by id,
 * replaced per report).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->string('static_site', 64)->nullable();
            $table->index('static_site');
        });

        Schema::table('servers', function (Blueprint $table): void {
            $table->jsonb('static_sites')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn('static_sites');
        });

        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropIndex(['static_site']);
            $table->dropColumn('static_site');
        });
    }
};
