<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payment_allocations DROP CONSTRAINT IF EXISTS payment_allocations_target_valid');
        }

        Schema::table('payment_allocations', function (Blueprint $table): void {
            $table->uuid('document_id')->nullable();
            $table->foreign('document_id')->references('id')->on('documents')->restrictOnDelete();
            $table->index(['company_id', 'document_id'], 'payment_allocations_tenant_document_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_target_valid CHECK ((receivable_id IS NOT NULL)::int + (payable_id IS NOT NULL)::int + (document_id IS NOT NULL)::int = 1)');
        }
    }

    public function down(): void
    {
        if (DB::table('payment_allocations')->whereNotNull('document_id')->exists()) {
            throw new RuntimeException('No se puede retirar el destino documental mientras existan anticipos aplicados en el POS.');
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payment_allocations DROP CONSTRAINT IF EXISTS payment_allocations_target_valid');
        }

        Schema::table('payment_allocations', function (Blueprint $table): void {
            $table->dropForeign(['document_id']);
            $table->dropIndex('payment_allocations_tenant_document_idx');
            $table->dropColumn('document_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_target_valid CHECK ((receivable_id IS NOT NULL)::int + (payable_id IS NOT NULL)::int = 1)');
        }
    }
};
