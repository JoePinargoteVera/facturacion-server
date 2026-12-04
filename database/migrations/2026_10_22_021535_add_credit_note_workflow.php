<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->foreignUuid('original_document_id')->nullable()->index()->constrained('documents')->restrictOnDelete();
            $table->foreignUuid('pos_refund_id')->nullable()->index()->constrained('pos_refunds')->restrictOnDelete();
            $table->string('credit_note_kind', 20)->nullable();
            $table->string('credit_note_reason', 300)->nullable();
            $table->json('credit_note_reference')->nullable();
            $table->boolean('credit_note_restock')->default(false);
            $table->timestamp('credit_applied_at')->nullable();
            $table->decimal('credited_amount', 18, 2)->default(0);
            $table->index(['company_id', 'original_document_id', 'status'], 'documents_credit_notes_idx');
        });
        Schema::table('document_items', function (Blueprint $table): void {
            $table->foreignUuid('original_document_item_id')->nullable()->index()->constrained('document_items')->restrictOnDelete();
        });
        Schema::table('receivables', function (Blueprint $table): void {
            $table->decimal('credited_amount', 18, 2)->default(0);
        });
        Schema::create('credit_note_settlements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->index()->constrained()->restrictOnDelete();
            $table->foreignUuid('credit_note_id')->index()->constrained('documents')->restrictOnDelete();
            $table->foreignUuid('receivable_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignUuid('pos_refund_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignUuid('payment_method_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignUuid('cash_session_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignUuid('cash_movement_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignUuid('created_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->string('kind', 20);
            $table->decimal('amount', 18, 2);
            $table->string('reference')->nullable();
            $table->timestamp('processed_at');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('credit_note_settlements');
        Schema::table('receivables', fn (Blueprint $table) => $table->dropColumn('credited_amount'));
        Schema::table('document_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('original_document_item_id'));
        Schema::table('documents', function (Blueprint $table): void {
            $table->dropIndex('documents_credit_notes_idx');
            $table->dropConstrainedForeignId('original_document_id');
            $table->dropConstrainedForeignId('pos_refund_id');
            $table->dropColumn(['credit_note_kind', 'credit_note_reason', 'credit_note_reference', 'credit_note_restock', 'credit_applied_at', 'credited_amount']);
        });
    }
};
