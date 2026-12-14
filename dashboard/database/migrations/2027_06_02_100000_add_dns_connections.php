<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Set up DNS (D156, docs/05 §5.1): a team's DNS provider token, used only
 * by the dashboard to write A, AAAA and CNAME records of the team's own
 * domains after a confirmed diff. The token is envelope encrypted (docs/09
 * R13), bound to `dns_connection|<team>|<public id>|token`; it never reaches
 * a server. `zones` lists the zones the token can edit (ids and names, no
 * secrets), refreshed by the read-only verify.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dns_connections', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->text('wrapped_dek');
            $table->string('kek_id', 64);
            $table->text('token');
            $table->jsonb('zones')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('last_error', 1024)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['team_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dns_connections');
    }
};
