<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rate limits at the edge (D147): a domain's typed rate limit (`rate_limit`,
 * written through App\Data\Domains\DomainRateLimitData; null = off) and the
 * per-minute counts of requests over it in the request metrics
 * (Report.metrics.requests[].rateLimited/rateDetected), summed by the
 * rollups like the other counters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table): void {
            $table->jsonb('rate_limit')->nullable();
        });

        Schema::table('request_metric_samples', function (Blueprint $table): void {
            $table->bigInteger('rate_limited')->default(0);
            $table->bigInteger('rate_detected')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('request_metric_samples', function (Blueprint $table): void {
            $table->dropColumn(['rate_limited', 'rate_detected']);
        });

        Schema::table('domains', function (Blueprint $table): void {
            $table->dropColumn('rate_limit');
        });
    }
};
