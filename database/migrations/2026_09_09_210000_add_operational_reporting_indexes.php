<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->index(['company_id', 'is_pos', 'pos_status', 'issued_at'], 'documents_pos_reporting_issued_idx');
            $table->index(['company_id', 'warehouse_id', 'issue_date'], 'documents_reporting_warehouse_idx');
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->index(['company_id', 'method', 'payment_date'], 'payments_reporting_method_date_idx');
            $table->index(['company_id', 'created_by', 'payment_date'], 'payments_reporting_user_date_idx');
            $table->index(['company_id', 'partner_id', 'payment_date'], 'payments_reporting_partner_date_idx');
        });
        Schema::table('expenses', function (Blueprint $table): void {
            $table->index(['company_id', 'status', 'expense_date'], 'expenses_reporting_status_date_idx');
            $table->index(['company_id', 'partner_id', 'expense_date'], 'expenses_reporting_partner_date_idx');
        });
        Schema::table('expense_payments', function (Blueprint $table): void {
            $table->index(['company_id', 'created_by', 'expense_id'], 'expense_payments_reporting_user_expense_idx');
        });
        Schema::table('pos_refunds', fn (Blueprint $table) => $table->index(['company_id', 'processed_at'], 'pos_refunds_reporting_date_idx'));
    }

    public function down(): void
    {
        Schema::table('pos_refunds', fn (Blueprint $table) => $table->dropIndex('pos_refunds_reporting_date_idx'));
        Schema::table('expense_payments', fn (Blueprint $table) => $table->dropIndex('expense_payments_reporting_user_expense_idx'));
        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropIndex('expenses_reporting_status_date_idx');
            $table->dropIndex('expenses_reporting_partner_date_idx');
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('payments_reporting_method_date_idx');
            $table->dropIndex('payments_reporting_user_date_idx');
            $table->dropIndex('payments_reporting_partner_date_idx');
        });
        Schema::table('documents', function (Blueprint $table): void {
            $table->dropIndex('documents_pos_reporting_issued_idx');
            $table->dropIndex('documents_reporting_warehouse_idx');
        });
    }
};
