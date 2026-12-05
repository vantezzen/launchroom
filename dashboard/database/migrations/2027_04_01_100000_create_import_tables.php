<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Project imports (D134, docs/25):
 *
 * - import_sources: a connected platform. The token is envelope encrypted
 *   (docs/09 R13, R50), bound to `import_source|<team>|<public id>|token`;
 *   it is deleted when the run finishes unless the user keeps the source.
 * - import_runs: one import. `inventory` (what the reader found), `vault`
 *   (every value it read and every value the user pasted) and `checkpoint`
 *   (a paused discovery) are sealed under the run's own key and deleted 7
 *   days after the run ends (`purged_at`). `choices` and the frozen `plan`
 *   hold refs only, never values.
 * - import_run_items: one row per project, logical database, volume and
 *   domain, with its step, status and the ids each step created (so a retry
 *   continues instead of creating twice).
 * - services.imported_from: where an imported service came from
 *   ({source, project, ref, scope}), for re-import detection.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_sources', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 24);
            $table->string('label', 100);
            // Self-hosted panels only: https://panel.example.com
            $table->string('base_url', 2048)->nullable();
            // The account or team name read when the token was verified (display).
            $table->string('account', 255)->nullable();
            // The team, workspace or org id at the source the token is limited to.
            $table->string('scope', 255)->nullable();
            $table->text('wrapped_dek');
            $table->string('kek_id', 64);
            $table->text('token')->nullable();
            // Owner-only: the panel may be on a private address (R5 LAN override).
            $table->boolean('allow_private_network')->default(false);
            // Keep the source connected after the run (else the token is deleted).
            $table->boolean('keep')->default(false);
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('last_error', 1024)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('team_id');
        });
        DB::statement("ALTER TABLE import_sources ADD CONSTRAINT import_sources_kind_check CHECK (kind IN ('dokploy', 'coolify', 'railway', 'heroku', 'vercel', 'netlify', 'render', 'supabase', 'fly', 'caprover', 'portainer', 'docker_host'))");

        Schema::create('import_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('import_source_id')->nullable()->constrained()->nullOnDelete();
            // Copied from the source, which may be removed when the run ends.
            $table->string('source_kind', 24);
            $table->string('source_label', 100);
            $table->string('status', 24);
            $table->text('wrapped_dek');
            $table->string('kek_id', 64);
            $table->text('inventory')->nullable();
            $table->text('vault')->nullable();
            $table->text('checkpoint')->nullable();
            // Discovery progress: {phase, done, total}.
            $table->jsonb('discovery')->default('{}');
            // A paused discovery (a rate limit) continues at this time.
            $table->timestamp('resume_at')->nullable();
            $table->jsonb('choices')->default('{}');
            // The plan frozen when the run started.
            $table->jsonb('plan')->nullable();
            $table->unsignedSmallInteger('projects_total')->default(0);
            $table->unsignedSmallInteger('projects_ready')->default(0);
            $table->unsignedBigInteger('bytes_expected')->default(0);
            $table->unsignedBigInteger('bytes_copied')->default(0);
            $table->string('error', 2048)->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            // When inventory, vault and checkpoint were deleted (7 days after the end).
            $table->timestamp('purged_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'status']);
        });
        DB::statement("ALTER TABLE import_runs ADD CONSTRAINT import_runs_status_check CHECK (status IN ('discovering', 'planning', 'running', 'needs_you', 'finished', 'finished_with_issues', 'cancelled'))");

        Schema::create('import_run_items', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('import_run_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            // The plan's key of the item (`data:<ref>:<database>`, a project key, …).
            $table->string('key', 255);
            // The plan's key of the project it belongs to.
            $table->string('project_key', 255);
            $table->unsignedSmallInteger('position');
            // Plan keys of the items it waits for.
            $table->jsonb('depends_on')->default('[]');
            $table->string('step', 24);
            $table->string('status', 16);
            $table->string('failed_step', 24)->nullable();
            $table->string('message', 2048)->nullable();
            $table->unsignedBigInteger('expected_bytes')->nullable();
            $table->unsignedBigInteger('copied_bytes')->nullable();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('service_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('data_import_run_id')->nullable()->constrained('data_import_runs')->nullOnDelete();
            $table->foreignId('deployment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['import_run_id', 'key']);
            $table->index(['import_run_id', 'position']);
        });
        DB::statement("ALTER TABLE import_run_items ADD CONSTRAINT import_run_items_kind_check CHECK (kind IN ('project', 'database', 'volume', 'domain'))");
        DB::statement("ALTER TABLE import_run_items ADD CONSTRAINT import_run_items_status_check CHECK (status IN ('pending', 'running', 'waiting', 'done', 'failed', 'skipped', 'cancelled'))");
        DB::statement("ALTER TABLE import_run_items ADD CONSTRAINT import_run_items_step_check CHECK (step IN ('create', 'prepare', 'wait_for_data', 'deploy', 'health', 'ready', 'reach', 'copy', 'verify', 'done', 'upload', 'fill', 'filled', 'dns', 'live'))");

        Schema::table('services', function (Blueprint $table): void {
            $table->jsonb('imported_from')->nullable();
        });
        DB::statement('CREATE INDEX services_imported_from_team ON services (team_id) WHERE imported_from IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS services_imported_from_team');
        Schema::table('services', function (Blueprint $table): void {
            $table->dropColumn('imported_from');
        });
        Schema::dropIfExists('import_run_items');
        Schema::dropIfExists('import_runs');
        Schema::dropIfExists('import_sources');
    }
};
