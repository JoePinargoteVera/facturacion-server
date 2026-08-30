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
            $table->index(['company_id', 'type', 'status', 'issue_date'], 'documents_reporting_type_status_date_idx');
            $table->index(['company_id', 'issued_by', 'issue_date'], 'documents_reporting_user_date_idx');
        });
        Schema::table('document_items', function (Blueprint $table): void {
            $table->index(['company_id', 'product_id', 'document_id'], 'document_items_reporting_product_idx');
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->index(['company_id', 'direction', 'entry_type', 'payment_date'], 'payments_reporting_flow_date_idx');
        });
        Schema::table('purchase_returns', function (Blueprint $table): void {
            $table->index(['company_id', 'return_date'], 'purchase_returns_reporting_date_idx');
        });
        Schema::table('inventories', function (Blueprint $table): void {
            $table->index(['company_id', 'warehouse_id', 'stock'], 'inventories_reporting_stock_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inventories', fn (Blueprint $table) => $table->dropIndex('inventories_reporting_stock_idx'));
        Schema::table('purchase_returns', fn (Blueprint $table) => $table->dropIndex('purchase_returns_reporting_date_idx'));
        Schema::table('payments', fn (Blueprint $table) => $table->dropIndex('payments_reporting_flow_date_idx'));
        Schema::table('document_items', fn (Blueprint $table) => $table->dropIndex('document_items_reporting_product_idx'));
        Schema::table('documents', function (Blueprint $table): void {
            $table->dropIndex('documents_reporting_type_status_date_idx');
            $table->dropIndex('documents_reporting_user_date_idx');
        });
    }
};
