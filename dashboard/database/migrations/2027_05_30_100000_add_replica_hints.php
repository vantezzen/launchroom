<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The CPU-bound hint (D153, docs/15 §2.5): `replica_hint` is the last
 * evaluation that found the service CPU-bound with room for another
 * replica (App\Data\Scaling\ReplicaHintFinding, null otherwise), written
 * by `launchroom:scaling:replica-hints` every 10 minutes;
 * `replica_hint_dismissed_at` hides it for 30 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_instances', function (Blueprint $table): void {
            $table->jsonb('replica_hint')->nullable();
            $table->timestamp('replica_hint_dismissed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('service_instances', function (Blueprint $table): void {
            $table->dropColumn(['replica_hint', 'replica_hint_dismissed_at']);
        });
    }
};
