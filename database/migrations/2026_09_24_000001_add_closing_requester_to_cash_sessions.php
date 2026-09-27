<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('cash_sessions', function (Blueprint $table): void {
            $table->foreignUuid('closing_requested_by')->nullable()->constrained('users')->nullOnDelete();
        });

        DB::table('cash_sessions')->whereNotNull('closing_started_at')
            ->update(['closing_requested_by' => DB::raw('user_id')]);
    }

    public function down(): void
    {
        Schema::table('cash_sessions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('closing_requested_by');
        });
    }
};
