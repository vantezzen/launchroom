<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Rebuild without cache (D132): a redeploy that builds again even when an
| image of the same commit and inputs exists, without BuildKit's layer cache.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->boolean('no_cache')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropColumn('no_cache');
        });
    }
};
