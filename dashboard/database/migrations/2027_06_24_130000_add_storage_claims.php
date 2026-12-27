<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which server uses a volume on a storage several servers reach (D170, docs/03 §14). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storage_servers', function (Blueprint $table): void {
            $table->jsonb('claims')->nullable();
        });
        Schema::table('volumes', function (Blueprint $table): void {
            $table->integer('claim_epoch')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('volumes', function (Blueprint $table): void {
            $table->dropColumn('claim_epoch');
        });
        Schema::table('storage_servers', function (Blueprint $table): void {
            $table->dropColumn('claims');
        });
    }
};
