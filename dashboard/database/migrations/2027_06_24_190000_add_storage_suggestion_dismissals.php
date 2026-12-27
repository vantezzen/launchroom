<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Storage suggestions someone dismissed, with how full things were then (D170). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_suggestion_dismissals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_instance_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            // Null: the server's own disk.
            $table->foreignId('storage_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('data_bytes');
            $table->unsignedBigInteger('total_bytes');
            $table->unsignedBigInteger('free_bytes');
            $table->foreignId('dismissed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_suggestion_dismissals');
    }
};
