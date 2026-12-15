<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Three stored copies of secret material, cleaned up:
 *
 * - Variables derived from another variable (`jwt("service_role", KEY)`,
 *   `meilisearch_key(…, KEY)`) are secrets (docs/06 §3.1). Rows saved as
 *   config before that rule become secrets; `jwt("anon", …)` stays public.
 *   Browser-inlined keys are left alone: they can't be secrets, and the
 *   variables page shows them like any other value.
 * - Deployment plans no longer keep the build's `secretsHash`, a digest of
 *   every build variable value (docs/04 §7).
 * - Stored idempotent API responses are encrypted now (docs/16 §2.1); the
 *   plaintext ones (at most 24 hours old) are dropped, so a retry of such a
 *   request runs again instead of replaying.
 *
 * The patterns are written out here on purpose, as they were.
 */
return new class extends Migration
{
    private const string DERIVED = '/^(?:jwt\("(?!anon")[a-z_][a-z0-9_]{0,62}"|meilisearch_key\("(?:search|admin)"),[A-Za-z_][A-Za-z0-9_]*\)$/D';

    private const string BROWSER_INLINED = '/^(?:NEXT_PUBLIC_|VITE_|PUBLIC_|REACT_APP_|EXPO_PUBLIC_|GATSBY_)/i';

    public function up(): void
    {
        DB::table('variables')
            ->where('type', 'config')
            ->whereNotNull('generator')
            ->select(['id', 'key', 'generator'])
            ->orderBy('id')
            ->each(static function (object $row): void {
                $generator = property_exists($row, 'generator') && is_string($row->generator) ? $row->generator : '';
                $key = property_exists($row, 'key') && is_string($row->key) ? $row->key : '';

                if (preg_match(self::DERIVED, $generator) === 1 && preg_match(self::BROWSER_INLINED, $key) !== 1) {
                    DB::table('variables')->where('id', $row->id)->update(['type' => 'secret']);
                }
            });

        DB::statement("UPDATE deployments SET plan = plan - 'secretsHash' WHERE plan IS NOT NULL AND jsonb_exists(plan, 'secretsHash')");

        DB::table('api_idempotency_keys')->delete();
    }

    public function down(): void {}
};
