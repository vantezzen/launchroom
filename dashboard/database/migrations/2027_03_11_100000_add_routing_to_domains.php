<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Typed routing per domain (D126, D127, docs/05 §5): a "Redirect to URL"
 * domain (`redirect`), a second port (`target_port`), response headers,
 * an IP allow-list and path rules to other services of the environment.
 * Environment protection for non-preview environments and webhook
 * exceptions for protected previews (D128). All JSON is written through
 * typed Data casts and validated by grammar on both sides (rule 5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table): void {
            $table->jsonb('redirect')->nullable();
            $table->unsignedInteger('target_port')->nullable();
            $table->jsonb('headers')->nullable();
            $table->jsonb('allow_from')->nullable();
            $table->jsonb('paths')->nullable();
        });

        Schema::table('environments', function (Blueprint $table): void {
            $table->jsonb('protection')->nullable();
        });

        Schema::table('preview_settings', function (Blueprint $table): void {
            $table->jsonb('protection_exceptions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('preview_settings', function (Blueprint $table): void {
            $table->dropColumn('protection_exceptions');
        });

        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn('protection');
        });

        Schema::table('domains', function (Blueprint $table): void {
            $table->dropColumn(['redirect', 'target_port', 'headers', 'allow_from', 'paths']);
        });
    }
};
