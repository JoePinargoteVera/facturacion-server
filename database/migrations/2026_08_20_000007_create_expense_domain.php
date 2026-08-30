<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->unique(['company_id', 'name']);
        });

        Schema::create('cost_centers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->string('code', 32);
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('expense_recurrences', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('expense_category_id');
            $table->uuid('partner_id')->nullable();
            $table->uuid('cost_center_id')->nullable();
            $table->string('description', 255);
            $table->string('frequency', 16);
            $table->unsignedSmallInteger('interval')->default(1);
            $table->unsignedSmallInteger('due_days')->default(0);
            $table->date('next_run_date');
            $table->date('ends_at')->nullable();
            $table->char('currency', 3)->default('USD');
            $table->decimal('subtotal', 18, 2);
            $table->decimal('tax_total', 18, 2)->default(0);
            $table->decimal('total', 18, 2);
            $table->text('notes')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('generated_count')->default(0);
            $table->timestamp('cancelled_at')->nullable();
            $table->uuid('cancelled_by')->nullable();
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('expense_category_id')->references('id')->on('expense_categories')->restrictOnDelete();
            $table->foreign('partner_id')->references('id')->on('partners')->nullOnDelete();
            $table->foreign('cost_center_id')->references('id')->on('cost_centers')->nullOnDelete();
            $table->foreign('cancelled_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['company_id', 'active', 'next_run_date']);
        });

        Schema::create('expenses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('expense_category_id');
            $table->uuid('partner_id')->nullable();
            $table->uuid('cost_center_id')->nullable();
            $table->uuid('recurrence_id')->nullable();
            $table->date('recurrence_occurrence_date')->nullable();
            $table->string('reference_number', 100)->nullable();
            $table->string('description', 255);
            $table->date('expense_date');
            $table->date('due_date')->nullable();
            $table->char('currency', 3)->default('USD');
            $table->decimal('subtotal', 18, 2);
            $table->decimal('tax_total', 18, 2)->default(0);
            $table->decimal('total', 18, 2);
            $table->decimal('paid_amount', 18, 2)->default(0);
            $table->decimal('balance', 18, 2);
            $table->string('status', 16)->default('pending');
            $table->text('notes')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->uuid('cancelled_by')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('expense_category_id')->references('id')->on('expense_categories')->restrictOnDelete();
            $table->foreign('partner_id')->references('id')->on('partners')->nullOnDelete();
            $table->foreign('cost_center_id')->references('id')->on('cost_centers')->nullOnDelete();
            $table->foreign('recurrence_id')->references('id')->on('expense_recurrences')->nullOnDelete();
            $table->foreign('cancelled_by')->references('id')->on('users')->nullOnDelete();
            $table->unique(['recurrence_id', 'recurrence_occurrence_date']);
            $table->index(['company_id', 'expense_date']);
            $table->index(['company_id', 'status', 'due_date']);
            $table->index(['company_id', 'expense_category_id', 'expense_date']);
            $table->index(['company_id', 'partner_id', 'expense_date']);
        });

        Schema::create('expense_payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('expense_id');
            $table->decimal('amount', 18, 2);
            $table->timestamp('paid_at');
            $table->string('method', 32);
            $table->string('reference', 120)->nullable();
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->uuid('reversed_by')->nullable();
            $table->text('reversal_reason')->nullable();
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('expense_id')->references('id')->on('expenses')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('reversed_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['company_id', 'paid_at']);
            $table->index(['expense_id', 'reversed_at']);
        });

        Schema::create('expense_attachments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('expense_id');
            $table->uuid('uploaded_by')->nullable();
            $table->string('disk', 32)->default('local');
            $table->string('path', 500);
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('expense_id')->references('id')->on('expenses')->cascadeOnDelete();
            $table->foreign('uploaded_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['expense_id', 'created_at']);
            $table->unique(['expense_id', 'sha256']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_attachments');
        Schema::dropIfExists('expense_payments');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_recurrences');
        Schema::dropIfExists('cost_centers');
        Schema::dropIfExists('expense_categories');
    }
};
