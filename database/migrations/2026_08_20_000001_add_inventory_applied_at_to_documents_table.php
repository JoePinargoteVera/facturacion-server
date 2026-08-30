<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->timestamp('inventory_applied_at')->nullable();
        });

        // Existing non-draft documents have already passed through the legacy
        // issuance path. Mark them as applied so a retry after deployment can
        // never subtract their inventory a second time.
        DB::table('documents')
            ->where('type', 'invoice')
            ->where('status', '<>', 'draft')
            ->update([
                'inventory_applied_at' => DB::raw('COALESCE(updated_at, created_at, CURRENT_TIMESTAMP)'),
            ]);
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->dropColumn('inventory_applied_at');
        });
    }
};
