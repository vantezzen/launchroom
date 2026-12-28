<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings → Email (D175): how this launchroom sends mail, a singleton
 * (id = 1). Without a row the `MAIL_*` values in `.env` apply. `settings`
 * holds the provider's non-secret fields, `secrets` its keys and passwords,
 * envelope encrypted (docs/09 R13).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->string('provider', 32);
            $table->jsonb('settings');
            $table->text('secrets')->nullable();
            $table->text('wrapped_dek')->nullable();
            $table->string('kek_id', 64)->nullable();
            $table->string('from_address', 254);
            $table->string('from_name', 100);
            $table->jsonb('last_check')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        DB::statement('ALTER TABLE mail_settings ADD CONSTRAINT mail_settings_singleton CHECK (id = 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_settings');
    }
};
