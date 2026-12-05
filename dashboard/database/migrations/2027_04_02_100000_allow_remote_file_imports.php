<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * D134.2: a D55 import run can read a dump at an HTTPS URL
 * (`db_import` source `remote_file`, a presigned link to a backup the old
 * platform wrote to S3), recorded as `data_import_runs.source_kind`
 * `remote_file`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE data_import_runs ALTER COLUMN source_kind TYPE varchar(16)');
        DB::statement('ALTER TABLE data_import_runs DROP CONSTRAINT IF EXISTS data_import_runs_source_check');
        DB::statement("ALTER TABLE data_import_runs ADD CONSTRAINT data_import_runs_source_check CHECK (source_kind IN ('file', 'url', 'remote_file'))");
    }

    public function down(): void
    {
        DB::statement("DELETE FROM data_import_runs WHERE source_kind = 'remote_file'");
        DB::statement('ALTER TABLE data_import_runs DROP CONSTRAINT IF EXISTS data_import_runs_source_check');
        DB::statement("ALTER TABLE data_import_runs ADD CONSTRAINT data_import_runs_source_check CHECK (source_kind IN ('file', 'url'))");
        DB::statement('ALTER TABLE data_import_runs ALTER COLUMN source_kind TYPE varchar(8)');
    }
};
