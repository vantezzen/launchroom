<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The kind of machine picked in Add server (D116): the waiting page keeps
 * showing it, and a Mac gets its command without sudo. Display only, one of
 * CreateEnrollmentData::MACHINES; older enrollments have none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_enrollments', function (Blueprint $table): void {
            $table->string('machine', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('server_enrollments', function (Blueprint $table): void {
            $table->dropColumn('machine');
        });
    }
};
