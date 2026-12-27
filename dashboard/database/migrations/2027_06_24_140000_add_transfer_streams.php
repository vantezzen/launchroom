<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Files that pass from one server to another in pieces (D170, docs/14 §13.5). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_transfers', function (Blueprint $table): void {
            $table->string('mode', 8)->default('staged');
            $table->unsignedInteger('next_chunk')->default(0);
            $table->unsignedInteger('acked_chunk')->default(0);
            // The import task's attempt that reads it.
            $table->unsignedInteger('target_attempt')->default(0);
            $table->unsignedBigInteger('expect_bytes')->nullable();
            // How often the import may still start.
            $table->unsignedSmallInteger('attempts_left')->nullable();
        });
        // Only ever inserted: a stream has up to 131,072 chunks.
        Schema::create('transfer_chunk_digests', function (Blueprint $table): void {
            $table->foreignId('transfer_id')->constrained('data_transfers')->cascadeOnDelete();
            $table->unsignedInteger('n');
            $table->char('sha256', 64);
            $table->primary(['transfer_id', 'n']);
        });
        Schema::table('server_move_items', function (Blueprint $table): void {
            $table->boolean('stream')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('server_move_items', function (Blueprint $table): void {
            $table->dropColumn('stream');
        });
        Schema::dropIfExists('transfer_chunk_digests');
        Schema::table('data_transfers', function (Blueprint $table): void {
            $table->dropColumn(['mode', 'next_chunk', 'acked_chunk', 'target_attempt', 'expect_bytes', 'attempts_left']);
        });
    }
};
