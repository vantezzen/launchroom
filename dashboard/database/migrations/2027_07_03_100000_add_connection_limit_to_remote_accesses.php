<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How many connections the server gave the role of a database opened with a token (D182). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('remote_accesses', function (Blueprint $table): void {
            $table->unsignedSmallInteger('connection_limit')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('remote_accesses', function (Blueprint $table): void {
            $table->dropColumn('connection_limit');
        });
    }
};
