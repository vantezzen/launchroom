<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Whether one server or several use a volume on a storage they all reach (D170, docs/03 §14). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('volumes', static function (Blueprint $table): void {
            $table->string('access')->default('one_server');
        });
    }

    public function down(): void
    {
        Schema::table('volumes', static function (Blueprint $table): void {
            $table->dropColumn('access');
        });
    }
};
