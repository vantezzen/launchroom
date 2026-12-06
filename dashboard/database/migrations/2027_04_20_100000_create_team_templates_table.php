<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A team's own templates (D136, docs/17 §3.6): the `launchroom.template/v1`
 * file as it was added (uploaded, pasted or read from an https URL), checked
 * by the same strict compiler as launchroom's templates every time it is
 * read. `slug` is the file's `id`, unique per team; `content_sha256` lets a
 * URL template say whether the file changed since it was fetched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('slug', 63);
            $table->string('name', 60);
            $table->string('source', 16);
            $table->string('source_url', 2048)->nullable();
            $table->text('content');
            $table->char('content_sha256', 64);
            $table->timestamp('fetched_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['team_id', 'slug']);
        });
        DB::statement("ALTER TABLE team_templates ADD CONSTRAINT team_templates_source_check CHECK (source IN ('upload', 'paste', 'url'))");
        DB::statement("ALTER TABLE team_templates ADD CONSTRAINT team_templates_url_check CHECK ((source = 'url') = (source_url IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('team_templates');
    }
};
