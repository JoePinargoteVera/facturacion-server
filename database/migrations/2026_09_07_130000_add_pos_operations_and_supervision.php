<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_sessions', function (Blueprint $table): void {
            $table->json('count_breakdown')->nullable();
            $table->text('difference_reason')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->foreign('approved_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('document_print_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('document_id');
            $table->uuid('user_id');
            $table->string('document_kind', 20)->default('ticket');
            $table->unsignedSmallInteger('paper_width_mm')->nullable();
            $table->timestampTz('printed_at');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('document_id')->references('id')->on('documents')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->index(['company_id', 'document_id', 'printed_at'], 'document_prints_document_date_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE document_print_events ADD CONSTRAINT document_prints_kind_valid CHECK (document_kind IN ('ticket', 'ride'))");
            DB::statement('ALTER TABLE document_print_events ADD CONSTRAINT document_prints_width_valid CHECK (paper_width_mm IS NULL OR paper_width_mm IN (58, 80))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('document_print_events');
        Schema::table('cash_sessions', function (Blueprint $table): void {
            $table->dropForeign(['approved_by']);
            $table->dropColumn(['count_breakdown', 'difference_reason', 'approved_by', 'approved_at']);
        });
    }
};
