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
        Schema::create('pos_refunds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('document_id');
            $table->uuid('cash_session_id');
            $table->uuid('payment_method_id');
            $table->decimal('total', 18, 2);
            $table->string('status', 24)->default('completed');
            $table->string('fiscal_status', 32);
            $table->string('reference', 255)->nullable();
            $table->text('reason');
            $table->boolean('restock')->default(true);
            $table->uuid('processed_by');
            $table->timestampTz('processed_at');
            $table->string('idempotency_key', 128);
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('document_id')->references('id')->on('documents')->restrictOnDelete();
            $table->foreign('cash_session_id')->references('id')->on('cash_sessions')->restrictOnDelete();
            $table->foreign('payment_method_id')->references('id')->on('payment_methods')->restrictOnDelete();
            $table->foreign('processed_by')->references('id')->on('users')->restrictOnDelete();
            $table->unique(['company_id', 'idempotency_key'], 'pos_refunds_company_key_unique');
            $table->index(['company_id', 'document_id', 'processed_at'], 'pos_refunds_document_date_idx');
            $table->index(['cash_session_id', 'processed_at'], 'pos_refunds_session_date_idx');
        });

        Schema::create('pos_refund_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('pos_refund_id');
            $table->uuid('document_item_id');
            $table->decimal('quantity', 18, 6);
            $table->decimal('total', 18, 2);
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('pos_refund_id')->references('id')->on('pos_refunds')->cascadeOnDelete();
            $table->foreign('document_item_id')->references('id')->on('document_items')->restrictOnDelete();
            $table->index(['document_item_id', 'created_at'], 'pos_refund_items_document_item_idx');
        });

        Schema::table('cash_movements', function (Blueprint $table): void {
            $table->uuid('pos_refund_id')->nullable();
            $table->foreign('pos_refund_id')->references('id')->on('pos_refunds')->restrictOnDelete();
            $table->unique('pos_refund_id', 'cash_movements_refund_unique');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE pos_refunds ADD CONSTRAINT pos_refunds_status_valid CHECK (status IN ('completed', 'reversed'))");
            DB::statement("ALTER TABLE pos_refunds ADD CONSTRAINT pos_refunds_fiscal_valid CHECK (fiscal_status IN ('not_required', 'credit_note_required', 'credit_note_issued'))");
            DB::statement('ALTER TABLE pos_refunds ADD CONSTRAINT pos_refunds_total_positive CHECK (total > 0)');
            DB::statement('ALTER TABLE pos_refund_items ADD CONSTRAINT pos_refund_items_values_positive CHECK (quantity > 0 AND total > 0)');
        }
    }

    public function down(): void
    {
        Schema::table('cash_movements', function (Blueprint $table): void {
            $table->dropForeign(['pos_refund_id']);
            $table->dropUnique('cash_movements_refund_unique');
            $table->dropColumn('pos_refund_id');
        });
        Schema::dropIfExists('pos_refund_items');
        Schema::dropIfExists('pos_refunds');
    }
};
