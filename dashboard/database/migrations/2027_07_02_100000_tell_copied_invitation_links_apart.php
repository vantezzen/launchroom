<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An invitation has a mailed token (`token_hash`, proves the address) and
 * the token of the link its inviter can copy (`link_token_hash`, proves
 * nothing; docs/09 R10, D175). Accounts made through a copied link are
 * vouched for instead of verified. Existing accounts keep their
 * `email_verified_at`; earlier invitations only had a mailed token.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_invitations', function (Blueprint $table): void {
            $table->string('link_token_hash', 64)->nullable()->unique()->after('token_hash');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('email_vouched_at')->nullable()->after('email_verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('email_vouched_at');
        });

        Schema::table('team_invitations', function (Blueprint $table): void {
            $table->dropColumn('link_token_hash');
        });
    }
};
