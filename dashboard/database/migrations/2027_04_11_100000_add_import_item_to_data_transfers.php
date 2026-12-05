<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * data_transfers.import_run_item_id: a dump uploaded from an import's run
 * page for one database item (docs/25 §6.2). The item copies it into its
 * own logical database; an upload on the service's Data tab has none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_transfers', function (Blueprint $table): void {
            $table->foreignId('import_run_item_id')->nullable()->constrained('import_run_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('data_transfers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('import_run_item_id');
        });
    }
};
