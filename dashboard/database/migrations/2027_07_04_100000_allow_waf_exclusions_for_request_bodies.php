<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A firewall exception without a rule leaves the POST bodies of one address
 * uninspected (D190). Such rows are unique per address too.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP INDEX waf_exclusions_unique');
        Schema::table('waf_exclusions', function (Blueprint $table): void {
            $table->integer('rule_id')->nullable()->change();
        });
        DB::statement("CREATE UNIQUE INDEX waf_exclusions_unique ON waf_exclusions (service_instance_id, COALESCE(rule_id, 0), COALESCE(path_prefix, ''), COALESCE(target, ''))");
    }

    public function down(): void
    {
        DB::table('waf_exclusions')->whereNull('rule_id')->delete();
        DB::statement('DROP INDEX waf_exclusions_unique');
        Schema::table('waf_exclusions', function (Blueprint $table): void {
            $table->integer('rule_id')->nullable(false)->change();
        });
        DB::statement("CREATE UNIQUE INDEX waf_exclusions_unique ON waf_exclusions (service_instance_id, rule_id, COALESCE(path_prefix, ''), COALESCE(target, ''))");
    }
};
