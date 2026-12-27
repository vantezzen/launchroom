<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Why a backup, restore, check or download has no file details (docs/14
 * §9.12; null when it has them), and when a new storage gets its first speed
 * test (D170).
 */
return new class extends Migration
{
    private const array TABLES = ['backup_runs', 'restore_runs', 'backup_verifications', 'data_export_runs'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, static fn (Blueprint $table) => $table->string('details_missing', 16)->nullable());
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_details_missing_check CHECK (details_missing IN ('unavailable', 'not_in_backup', 'not_copied'))");
        }

        Schema::table('storages', static function (Blueprint $table): void {
            // Null: it was tested, or nobody waits for a test.
            $table->timestamp('first_test_due_at')->nullable();
            $table->unsignedTinyInteger('first_test_tries')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('storages', static fn (Blueprint $table) => $table->dropColumn(['first_test_due_at', 'first_test_tries']));

        foreach (self::TABLES as $name) {
            Schema::table($name, static fn (Blueprint $table) => $table->dropColumn('details_missing'));
        }
    }
};
