<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A server that lost its login to the private network gets a new key
 * (docs/05 §2), and a move loads each image before it stops the service
 * (docs/14 §13.2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->timestamp('mesh_login_lost_at')->nullable();
            $table->unsignedSmallInteger('mesh_rejoin_tries')->default(0);
            $table->timestamp('mesh_rejoin_at')->nullable();
        });

        Schema::table('server_move_items', function (Blueprint $table): void {
            $table->string('image', 512)->nullable();
            $table->foreignId('image_task_id')->nullable()->constrained('daemon_tasks')->nullOnDelete();
            $table->timestamp('image_loaded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('server_move_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('image_task_id');
            $table->dropColumn(['image', 'image_loaded_at']);
        });

        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['mesh_login_lost_at', 'mesh_rejoin_tries', 'mesh_rejoin_at']);
        });
    }
};
