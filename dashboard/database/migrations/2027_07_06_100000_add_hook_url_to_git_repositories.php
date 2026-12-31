<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('git_repositories', function (Blueprint $table): void {
            // Where the webhook delivers to; null: registered before this column.
            $table->string('hook_url', 2048)->nullable()->after('hook_id');
        });
    }

    public function down(): void
    {
        Schema::table('git_repositories', function (Blueprint $table): void {
            $table->dropColumn('hook_url');
        });
    }
};
