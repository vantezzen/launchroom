<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The size of each volume over time (D172): who makes a disk fill up, and how fast. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('volume_usage_samples', function (Blueprint $table): void {
            $table->foreignId('volume_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('at');
            $table->unsignedBigInteger('used_mb');
            // Where the data was then: a move starts a new history on another disk.
            $table->foreignId('server_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('storage_id')->nullable()->constrained()->nullOnDelete();

            $table->primary(['volume_id', 'at']);
            $table->index('at');
            $table->index(['server_id', 'at']);
            $table->index(['storage_id', 'at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('volume_usage_samples');
    }
};
