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
        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->string('type', 24)->default('other');
            $table->boolean('affects_cash')->default(false);
            $table->boolean('requires_reference')->default(false);
            $table->index(['company_id', 'active', 'type'], 'payment_methods_pos_lookup_idx');
        });

        DB::table('payment_methods')->orderBy('id')->each(function (object $method): void {
            $name = mb_strtolower(trim((string) $method->name));
            $type = match (true) {
                str_contains($name, 'efect') => 'cash',
                str_contains($name, 'transfer'), str_contains($name, 'banco') => 'bank_transfer',
                str_contains($name, 'tarjet') => 'card',
                str_contains($name, 'cheque') => 'check',
                default => 'other',
            };

            DB::table('payment_methods')->where('id', $method->id)->update([
                'type' => $type,
                'affects_cash' => $type === 'cash',
            ]);
        });

        Schema::create('cash_registers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('warehouse_id')->nullable();
            $table->string('name', 120);
            $table->string('code', 40);
            $table->char('establishment', 3)->nullable();
            $table->char('emission_point', 3)->nullable();
            $table->boolean('active')->default(true);
            $table->json('settings')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('warehouse_id')->references('id')->on('warehouses')->nullOnDelete();
            $table->unique(['company_id', 'code'], 'cash_registers_company_code_unique');
            $table->unique(['company_id', 'id'], 'cash_registers_company_id_unique');
            $table->index(['company_id', 'active', 'name'], 'cash_registers_company_active_idx');
        });

        Schema::create('cash_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('cash_register_id');
            $table->uuid('user_id');
            $table->string('status', 20)->default('open');
            $table->decimal('opening_amount', 18, 2)->default(0);
            $table->timestampTz('opened_at');
            $table->text('opening_notes')->nullable();
            $table->timestampTz('closing_started_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->decimal('expected_cash', 18, 2)->nullable();
            $table->decimal('counted_cash', 18, 2)->nullable();
            $table->decimal('difference', 18, 2)->nullable();
            $table->text('closing_notes')->nullable();
            $table->uuid('opened_by');
            $table->uuid('closed_by')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('cash_register_id')->references('id')->on('cash_registers')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('opened_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('closed_by')->references('id')->on('users')->nullOnDelete();
            $table->unique(['company_id', 'id'], 'cash_sessions_company_id_unique');
            $table->index(['company_id', 'status', 'opened_at'], 'cash_sessions_company_status_idx');
            $table->index(['cash_register_id', 'opened_at'], 'cash_sessions_register_opened_idx');
            $table->index(['user_id', 'opened_at'], 'cash_sessions_user_opened_idx');
        });

        Schema::table('documents', function (Blueprint $table): void {
            $table->uuid('cash_register_id')->nullable();
            $table->uuid('cash_session_id')->nullable();
            $table->uuid('warehouse_id')->nullable();
            $table->boolean('is_pos')->default(false);
            $table->string('pos_status', 20)->nullable();
            $table->string('pos_reference', 80)->nullable();
            $table->timestampTz('parked_at')->nullable();

            $table->foreign('cash_register_id')->references('id')->on('cash_registers')->nullOnDelete();
            $table->foreign('cash_session_id')->references('id')->on('cash_sessions')->nullOnDelete();
            $table->foreign('warehouse_id')->references('id')->on('warehouses')->nullOnDelete();
            $table->index(['company_id', 'cash_session_id', 'status'], 'documents_cash_session_status_idx');
            $table->index(['company_id', 'pos_status', 'parked_at'], 'documents_pos_status_idx');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->uuid('payment_method_id')->nullable();
            $table->uuid('cash_session_id')->nullable();
            $table->decimal('received_amount', 18, 2)->nullable();
            $table->decimal('change_amount', 18, 2)->default(0);

            $table->foreign('payment_method_id')->references('id')->on('payment_methods')->nullOnDelete();
            $table->foreign('cash_session_id')->references('id')->on('cash_sessions')->nullOnDelete();
            $table->index(['company_id', 'cash_session_id', 'payment_date'], 'payments_cash_session_date_idx');
            $table->index(['company_id', 'payment_method_id', 'payment_date'], 'payments_method_date_idx');
        });

        Schema::create('cash_movements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('cash_session_id');
            $table->string('type', 24);
            $table->string('direction', 3);
            $table->decimal('amount', 18, 2);
            $table->uuid('document_id')->nullable();
            $table->uuid('payment_id')->nullable();
            $table->uuid('expense_id')->nullable();
            $table->string('reference', 255)->nullable();
            $table->text('reason')->nullable();
            $table->timestampTz('occurred_at');
            $table->uuid('created_by');
            $table->uuid('reversal_of_id')->nullable();
            $table->string('idempotency_key', 128)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('cash_session_id')->references('id')->on('cash_sessions')->restrictOnDelete();
            $table->foreign('document_id')->references('id')->on('documents')->restrictOnDelete();
            $table->foreign('payment_id')->references('id')->on('payments')->restrictOnDelete();
            $table->foreign('expense_id')->references('id')->on('expenses')->restrictOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
            $table->unique(['company_id', 'id'], 'cash_movements_company_id_unique');
            $table->unique('payment_id', 'cash_movements_payment_unique');
            $table->unique('reversal_of_id', 'cash_movements_reversal_unique');
            $table->unique(['cash_session_id', 'idempotency_key'], 'cash_movements_session_key_unique');
            $table->index(['cash_session_id', 'occurred_at'], 'cash_movements_session_date_idx');
            $table->index(['company_id', 'type', 'occurred_at'], 'cash_movements_company_type_idx');
            $table->index('document_id', 'cash_movements_document_idx');
        });

        Schema::table('cash_movements', function (Blueprint $table): void {
            $table->foreign('reversal_of_id')->references('id')->on('cash_movements')->restrictOnDelete();
        });

        $this->createDatabaseConstraints();
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_movements');

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropForeign(['payment_method_id']);
            $table->dropForeign(['cash_session_id']);
            $table->dropIndex('payments_cash_session_date_idx');
            $table->dropIndex('payments_method_date_idx');
            $table->dropColumn(['payment_method_id', 'cash_session_id', 'received_amount', 'change_amount']);
        });

        Schema::table('documents', function (Blueprint $table): void {
            $table->dropForeign(['cash_register_id']);
            $table->dropForeign(['cash_session_id']);
            $table->dropForeign(['warehouse_id']);
            $table->dropIndex('documents_cash_session_status_idx');
            $table->dropIndex('documents_pos_status_idx');
            $table->dropColumn(['cash_register_id', 'cash_session_id', 'warehouse_id', 'is_pos', 'pos_status', 'pos_reference', 'parked_at']);
        });

        Schema::dropIfExists('cash_sessions');
        Schema::dropIfExists('cash_registers');

        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->dropIndex('payment_methods_pos_lookup_idx');
            $table->dropColumn(['type', 'affects_cash', 'requires_reference']);
        });
    }

    private function createDatabaseConstraints(): void
    {
        $openPredicate = DB::getDriverName() === 'pgsql'
            ? "status IN ('open', 'closing')"
            : "status IN ('open', 'closing')";

        DB::statement("CREATE UNIQUE INDEX cash_sessions_one_operational_register ON cash_sessions (cash_register_id) WHERE {$openPredicate}");
        DB::statement("CREATE UNIQUE INDEX cash_sessions_one_operational_user ON cash_sessions (user_id) WHERE {$openPredicate}");
        DB::statement('CREATE UNIQUE INDEX documents_pos_reference_unique ON documents (company_id, pos_reference) WHERE pos_reference IS NOT NULL');

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("ALTER TABLE cash_registers ADD CONSTRAINT cash_registers_text_valid CHECK (btrim(name) <> '' AND btrim(code) <> '')");
        DB::statement("ALTER TABLE cash_registers ADD CONSTRAINT cash_registers_sri_codes_valid CHECK ((establishment IS NULL OR establishment ~ '^[0-9]{3}$') AND (emission_point IS NULL OR emission_point ~ '^[0-9]{3}$'))");
        DB::statement("ALTER TABLE cash_sessions ADD CONSTRAINT cash_sessions_status_valid CHECK (status IN ('open', 'closing', 'closed', 'cancelled'))");
        DB::statement('ALTER TABLE cash_sessions ADD CONSTRAINT cash_sessions_amounts_valid CHECK (opening_amount >= 0 AND (counted_cash IS NULL OR counted_cash >= 0))');
        DB::statement("ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_type_valid CHECK (type IN ('opening', 'sale', 'refund', 'cash_in', 'cash_out', 'expense', 'withdrawal', 'deposit', 'adjustment', 'reversal'))");
        DB::statement("ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_direction_valid CHECK (direction IN ('in', 'out'))");
        DB::statement('ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_amount_positive CHECK (amount > 0)');
        DB::statement("ALTER TABLE payment_methods ADD CONSTRAINT payment_methods_type_valid CHECK (type IN ('cash', 'bank_transfer', 'card', 'check', 'credit', 'other'))");
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_tender_valid CHECK ((received_amount IS NULL OR received_amount >= amount) AND change_amount >= 0)');
    }
};
