<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Same-server volume copies (D142): a volume import whose source is
 * another platform's volume on the same server (`source_kind`
 * `same_host`, the volume's name in `source_label`).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE data_import_runs ALTER COLUMN source_kind TYPE varchar(16)');
        DB::statement('ALTER TABLE data_import_runs DROP CONSTRAINT data_import_runs_source_check');
        DB::statement("ALTER TABLE data_import_runs ADD CONSTRAINT data_import_runs_source_check CHECK (source_kind IN ('file', 'url', 'same_host'))");
    }

    public function down(): void
    {
        DB::statement("DELETE FROM data_import_runs WHERE source_kind = 'same_host'");
        DB::statement('ALTER TABLE data_import_runs DROP CONSTRAINT data_import_runs_source_check');
        DB::statement("ALTER TABLE data_import_runs ADD CONSTRAINT data_import_runs_source_check CHECK (source_kind IN ('file', 'url'))");
        DB::statement('ALTER TABLE data_import_runs ALTER COLUMN source_kind TYPE varchar(8)');
    }
};
