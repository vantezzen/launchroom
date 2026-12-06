<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Security patches at build time (D140, docs/04 §15): the list a deployment
| sends its build (protocol BuildInputs.securityPatches), fixed when the
| deployment is created so the build key and the build agree. What the
| build did with each is in plan.summary.securityPatches. Null: none.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->jsonb('security_patches')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropColumn('security_patches');
        });
    }
};
