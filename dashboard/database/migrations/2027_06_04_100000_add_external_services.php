<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * External services (D159, docs/04 §1): a service kind that runs nothing.
 * Its values are ordinary variables; this column keeps the last read-only
 * check per environment (outcome, one sentence, when, the host the values
 * point at) for the node's status. Never a value.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE services DROP CONSTRAINT services_kind_check');
        DB::statement("ALTER TABLE services ADD CONSTRAINT services_kind_check CHECK (kind IN ('app', 'image', 'database', 'worker', 'cron', 'bucket', 'external'))");

        Schema::table('service_instances', function (Blueprint $table): void {
            $table->jsonb('external_check')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('service_instances', function (Blueprint $table): void {
            $table->dropColumn('external_check');
        });

        DB::statement("DELETE FROM services WHERE kind = 'external'");
        DB::statement('ALTER TABLE services DROP CONSTRAINT services_kind_check');
        DB::statement("ALTER TABLE services ADD CONSTRAINT services_kind_check CHECK (kind IN ('app', 'image', 'database', 'worker', 'cron', 'bucket'))");
    }
};
