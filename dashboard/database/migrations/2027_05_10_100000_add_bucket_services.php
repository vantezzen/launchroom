<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bucket services (D144): the service kind `bucket`, and import items of
 * kind `bucket` (object storage copied into a Bucket service or a Supabase
 * template's storage).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE services DROP CONSTRAINT services_kind_check');
        DB::statement("ALTER TABLE services ADD CONSTRAINT services_kind_check CHECK (kind IN ('app', 'image', 'database', 'worker', 'cron', 'bucket'))");
        DB::statement('ALTER TABLE import_run_items DROP CONSTRAINT import_run_items_kind_check');
        DB::statement("ALTER TABLE import_run_items ADD CONSTRAINT import_run_items_kind_check CHECK (kind IN ('project', 'database', 'volume', 'domain', 'bucket'))");
        DB::statement('ALTER TABLE import_run_items DROP CONSTRAINT import_run_items_step_check');
        DB::statement("ALTER TABLE import_run_items ADD CONSTRAINT import_run_items_step_check CHECK (step IN ('create', 'prepare', 'wait_for_data', 'deploy', 'health', 'ready', 'reach', 'copy', 'verify', 'done', 'upload', 'fill', 'filled', 'dns', 'live', 'list_files', 'copy_files', 'files_copied'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE import_run_items DROP CONSTRAINT import_run_items_step_check');
        DB::statement("ALTER TABLE import_run_items ADD CONSTRAINT import_run_items_step_check CHECK (step IN ('create', 'prepare', 'wait_for_data', 'deploy', 'health', 'ready', 'reach', 'copy', 'verify', 'done', 'upload', 'fill', 'filled', 'dns', 'live'))");
        DB::statement('ALTER TABLE import_run_items DROP CONSTRAINT import_run_items_kind_check');
        DB::statement("ALTER TABLE import_run_items ADD CONSTRAINT import_run_items_kind_check CHECK (kind IN ('project', 'database', 'volume', 'domain'))");
        DB::statement('ALTER TABLE services DROP CONSTRAINT services_kind_check');
        DB::statement("ALTER TABLE services ADD CONSTRAINT services_kind_check CHECK (kind IN ('app', 'image', 'database', 'worker', 'cron'))");
    }
};
