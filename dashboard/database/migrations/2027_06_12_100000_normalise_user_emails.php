<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Account e-mail addresses are compared case-insensitively (docs/09 R10):
 * sign-in, password reset and the recovery commands lowercase what they look
 * up, so every stored address is now lowercase and unique by `lower(email)`.
 *
 * Addresses that only differ in case collide. The account that can sign in
 * today keeps the address (the one already stored lowercase, else the
 * verified one, else the oldest); the others get an unreachable placeholder
 * address and lose their verification, and their ids are logged for the
 * instance owner. With a mixed-case address none of them could sign in with
 * a password before this, so nobody loses a working sign-in.
 *
 * Also adds `pending_email` (an e-mail change waits there until the new
 * address is confirmed) and `session_epoch` (bumped on credential changes;
 * sessions signed in under an older epoch are signed out).
 */
return new class extends Migration
{
    public function up(): void
    {
        $groups = DB::table('users')
            ->selectRaw('lower(trim(email)) as normalised')
            ->groupByRaw('lower(trim(email))')
            ->havingRaw('count(*) > 1')
            ->pluck('normalised');

        foreach ($groups as $normalised) {
            $rows = DB::table('users')
                ->whereRaw('lower(trim(email)) = ?', [$normalised])
                ->orderBy('id')
                ->get(['id', 'email', 'email_verified_at']);

            $keeper = $rows->first(fn (object $row): bool => $row->email === $normalised)
                ?? $rows->first(fn (object $row): bool => $row->email_verified_at !== null)
                ?? $rows->first();

            foreach ($rows as $row) {
                if ($row->id === $keeper?->id) {
                    continue;
                }

                $id = is_numeric($row->id) ? (string) $row->id : '';

                DB::table('users')->where('id', $row->id)->update([
                    'email' => "duplicate-{$id}@accounts.launchroom.invalid",
                    'email_verified_at' => null,
                ]);

                Log::warning('An account shared its e-mail address with another one (differing only in case) and got a placeholder address. Give it its own address in the database or delete it.', ['user_id' => $row->id, 'kept_by' => $keeper?->id]);
            }
        }

        DB::statement('UPDATE users SET email = lower(trim(email)) WHERE email <> lower(trim(email))');

        Schema::table('users', function (Blueprint $table): void {
            $table->string('pending_email')->nullable()->after('email_verified_at');
            $table->unsignedInteger('session_epoch')->default(0)->after('remember_token');
        });

        DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON users (lower(email))');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS users_email_lower_unique');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['pending_email', 'session_epoch']);
        });
    }
};
