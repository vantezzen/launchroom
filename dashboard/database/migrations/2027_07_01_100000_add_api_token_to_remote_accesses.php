<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The API token that opened a database (D182). No foreign key: revoking
 * deletes the token, and the id has to stay so the next heartbeat ends the
 * access (RemoteAccessGate).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('remote_accesses', function (Blueprint $table): void {
            $table->unsignedBigInteger('api_token_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('remote_accesses', function (Blueprint $table): void {
            $table->dropColumn('api_token_id');
        });
    }
};
