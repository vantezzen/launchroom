<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bot protection at the edge (D158): a domain's typed bot check
 * (`bot_check`, written through App\Data\Domains\DomainBotCheckData; null =
 * off), the team's bot check keys (one AES-256 key per team at a time,
 * envelope-encrypted, docs/09 R13; the id is the key id in the pass cookie,
 * a random uint32 chosen before the row is sealed; rotated every 30 days,
 * deleted 7 days after retirement by App\Actions\Security\ProvisionBotCheckKeys)
 * and the per-minute bot check counts in the request metrics
 * (Report.metrics.requests[].bot*), summed by the rollups.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table): void {
            $table->jsonb('bot_check')->nullable();
        });

        Schema::create('bot_check_keys', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->text('ciphertext');
            $table->text('wrapped_dek');
            $table->string('kek_id', 64);
            $table->timestamp('created_at');
            $table->timestamp('retired_at')->nullable();

            $table->index(['team_id', 'retired_at']);
        });

        Schema::table('request_metric_samples', function (Blueprint $table): void {
            $table->bigInteger('bot_challenged')->default(0);
            $table->bigInteger('bot_passed')->default(0);
            $table->bigInteger('bot_failed')->default(0);
            $table->bigInteger('bot_crawler')->default(0);
            $table->bigInteger('bot_detected')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('request_metric_samples', function (Blueprint $table): void {
            $table->dropColumn(['bot_challenged', 'bot_passed', 'bot_failed', 'bot_crawler', 'bot_detected']);
        });

        Schema::dropIfExists('bot_check_keys');

        Schema::table('domains', function (Blueprint $table): void {
            $table->dropColumn('bot_check');
        });
    }
};
