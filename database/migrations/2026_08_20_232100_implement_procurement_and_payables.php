<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_roles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('partner_id');
            $table->string('role', 20);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('partner_id')->references('id')->on('partners')->cascadeOnDelete();
            $table->unique(['company_id', 'partner_id', 'role'], 'partner_roles_tenant_partner_role_unique');
            $table->index(['company_id', 'role', 'active'], 'partner_roles_tenant_role_active_idx');
        });

        DB::table('partners')->orderBy('id')->each(function (object $partner): void {
            DB::table('partner_roles')->insert([
                'id' => (string) Str::uuid(),
                'company_id' => $partner->company_id,
                'partner_id' => $partner->id,
                'role' => $partner->type,
                'active' => $partner->active,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        Schema::create('purchases', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('supplier_id');
            $table->uuid('warehouse_id')->nullable();
            $table->string('number', 100);
            $table->date('issue_date');
            $table->date('due_date')->nullable();
            $table->char('currency', 3)->default('USD');
            $table->string('status', 24)->default('draft');
            $table->decimal('subtotal', 18, 2);
            $table->decimal('discount_total', 18, 2)->default(0);
            $table->decimal('tax_total', 18, 2)->default(0);
            $table->decimal('total', 18, 2);
            $table->text('notes')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->uuid('received_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->uuid('cancelled_by')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('supplier_id')->references('id')->on('partners')->restrictOnDelete();
            $table->foreign('warehouse_id')->references('id')->on('warehouses')->nullOnDelete();
            $table->foreign('received_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('cancelled_by')->references('id')->on('users')->nullOnDelete();
            $table->unique(['company_id', 'id'], 'purchases_tenant_id_unique');
            $table->index(['company_id', 'status', 'issue_date'], 'purchases_tenant_status_date_idx');
            $table->index(['company_id', 'supplier_id', 'issue_date'], 'purchases_tenant_supplier_date_idx');
        });
        DB::statement('CREATE UNIQUE INDEX purchases_supplier_number_unique ON purchases (company_id, supplier_id, lower(trim(number)))');

        Schema::create('purchase_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('purchase_id');
            $table->uuid('product_id')->nullable();
            $table->uuid('tax_id')->nullable();
            $table->uuid('warehouse_id')->nullable();
            $table->unsignedInteger('line_number');
            $table->string('description', 255);
            $table->decimal('quantity', 18, 4);
            $table->decimal('returned_quantity', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 6);
            $table->decimal('discount', 18, 2)->default(0);
            $table->decimal('tax_rate', 8, 4)->default(0);
            $table->decimal('subtotal', 18, 2);
            $table->decimal('tax_total', 18, 2)->default(0);
            $table->decimal('total', 18, 2);
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('purchase_id')->references('id')->on('purchases')->cascadeOnDelete();
            $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();
            $table->foreign('tax_id')->references('id')->on('taxes')->nullOnDelete();
            $table->foreign('warehouse_id')->references('id')->on('warehouses')->nullOnDelete();
            $table->unique(['company_id', 'id'], 'purchase_items_tenant_id_unique');
            $table->unique(['company_id', 'purchase_id', 'line_number'], 'purchase_items_tenant_line_unique');
        });

        Schema::create('purchase_returns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('purchase_id');
            $table->string('number', 100);
            $table->date('return_date');
            $table->decimal('total', 18, 2);
            $table->text('reason');
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('purchase_id')->references('id')->on('purchases')->restrictOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->unique(['company_id', 'id'], 'purchase_returns_tenant_id_unique');
            $table->unique(['company_id', 'purchase_id', 'number'], 'purchase_returns_tenant_number_unique');
        });

        Schema::create('purchase_return_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('purchase_return_id');
            $table->uuid('purchase_item_id');
            $table->uuid('product_id')->nullable();
            $table->uuid('warehouse_id')->nullable();
            $table->decimal('quantity', 18, 4);
            $table->decimal('unit_cost', 18, 6);
            $table->decimal('total', 18, 2);
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('purchase_return_id')->references('id')->on('purchase_returns')->cascadeOnDelete();
            $table->foreign('purchase_item_id')->references('id')->on('purchase_items')->restrictOnDelete();
            $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();
            $table->foreign('warehouse_id')->references('id')->on('warehouses')->nullOnDelete();
            $table->unique(['company_id', 'purchase_return_id', 'purchase_item_id'], 'purchase_return_items_line_unique');
        });

        Schema::create('purchase_attachments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('purchase_id');
            $table->uuid('uploaded_by')->nullable();
            $table->string('disk', 32)->default('local');
            $table->string('path', 500);
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('purchase_id')->references('id')->on('purchases')->cascadeOnDelete();
            $table->foreign('uploaded_by')->references('id')->on('users')->nullOnDelete();
            $table->unique(['purchase_id', 'sha256'], 'purchase_attachments_hash_unique');
        });

        Schema::create('payables', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('purchase_id')->nullable();
            $table->uuid('expense_id')->nullable();
            $table->uuid('partner_id');
            $table->unsignedInteger('installment_number')->default(1);
            $table->date('due_date');
            $table->char('currency', 3)->default('USD');
            $table->decimal('amount', 18, 2);
            $table->decimal('paid_amount', 18, 2)->default(0);
            $table->decimal('credit_amount', 18, 2)->default(0);
            $table->decimal('balance', 18, 2);
            $table->string('status', 20)->default('open');
            $table->timestamps();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('purchase_id')->references('id')->on('purchases')->cascadeOnDelete();
            $table->foreign('expense_id')->references('id')->on('expenses')->cascadeOnDelete();
            $table->foreign('partner_id')->references('id')->on('partners')->restrictOnDelete();
            $table->unique(['company_id', 'id'], 'payables_tenant_id_unique');
            $table->index(['company_id', 'status', 'due_date'], 'payables_tenant_status_due_idx');
            $table->index(['company_id', 'partner_id', 'due_date'], 'payables_tenant_partner_due_idx');
        });
        DB::statement('CREATE UNIQUE INDEX payables_purchase_installment_unique ON payables (company_id, purchase_id, installment_number) WHERE purchase_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX payables_expense_installment_unique ON payables (company_id, expense_id, installment_number) WHERE expense_id IS NOT NULL');

        Schema::table('payments', function (Blueprint $table): void {
            $table->string('direction', 12)->default('inbound');
            $table->index(['company_id', 'direction', 'payment_date'], 'payments_tenant_direction_date_idx');
        });
        Schema::table('payment_allocations', function (Blueprint $table): void {
            $table->uuid('receivable_id')->nullable()->change();
            $table->uuid('payable_id')->nullable();
            $table->foreign('payable_id')->references('id')->on('payables')->restrictOnDelete();
            $table->index(['company_id', 'payable_id'], 'payment_allocations_tenant_payable_idx');
        });
        Schema::table('expense_payments', function (Blueprint $table): void {
            $table->uuid('ledger_payment_id')->nullable();
            $table->uuid('ledger_allocation_id')->nullable();
            $table->foreign('ledger_payment_id')->references('id')->on('payments')->restrictOnDelete();
            $table->foreign('ledger_allocation_id')->references('id')->on('payment_allocations')->restrictOnDelete();
            $table->unique('ledger_allocation_id', 'expense_payments_ledger_allocation_unique');
        });

        $this->backfillExpensePayables();

        if (DB::getDriverName() === 'pgsql') {
            $this->createPostgresConstraints();
        }
    }

    public function down(): void
    {
        if (DB::table('payments')->where('direction', 'outbound')->exists()) {
            throw new RuntimeException('No se puede revertir la Fase 4 mientras existan pagos salientes.');
        }

        if (DB::getDriverName() === 'pgsql') {
            foreach ($this->postgresForeignKeys() as [$table, $constraint]) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$constraint}");
            }
            foreach ([
                ['partner_roles', 'partner_roles_role_valid'], ['purchases', 'purchases_status_valid'],
                ['purchase_items', 'purchase_items_amounts_valid'], ['purchase_return_items', 'purchase_return_items_amounts_valid'],
                ['payables', 'payables_source_valid'], ['payables', 'payables_amounts_valid'],
                ['payables', 'payables_status_valid'], ['payments', 'payments_direction_valid'],
                ['payment_allocations', 'payment_allocations_target_valid'],
            ] as [$table, $constraint]) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$constraint}");
            }
            DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_entry_type_valid');
            DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_entry_type_valid CHECK (entry_type IN ('receipt', 'reversal'))");
        }

        Schema::table('expense_payments', function (Blueprint $table): void {
            $table->dropForeign(['ledger_payment_id']);
            $table->dropForeign(['ledger_allocation_id']);
            $table->dropUnique('expense_payments_ledger_allocation_unique');
            $table->dropColumn(['ledger_payment_id', 'ledger_allocation_id']);
        });
        Schema::table('payment_allocations', function (Blueprint $table): void {
            $table->dropForeign(['payable_id']);
            $table->dropIndex('payment_allocations_tenant_payable_idx');
            $table->dropColumn('payable_id');
            $table->uuid('receivable_id')->nullable(false)->change();
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('payments_tenant_direction_date_idx');
            $table->dropColumn('direction');
        });

        Schema::dropIfExists('payables');
        Schema::dropIfExists('purchase_attachments');
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');
        Schema::dropIfExists('purchase_items');
        Schema::dropIfExists('purchases');
        Schema::dropIfExists('partner_roles');
    }

    private function backfillExpensePayables(): void
    {
        DB::table('expenses')->whereNotNull('partner_id')->orderBy('id')->each(function (object $expense): void {
            $existingRole = DB::table('partner_roles')->where([
                'company_id' => $expense->company_id,
                'partner_id' => $expense->partner_id,
                'role' => 'supplier',
            ])->exists();
            if (! $existingRole) {
                DB::table('partner_roles')->insert([
                    'id' => (string) Str::uuid(),
                    'company_id' => $expense->company_id,
                    'partner_id' => $expense->partner_id,
                    'role' => 'supplier',
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $status = match ($expense->status) {
                'pending' => 'open',
                'partial', 'paid', 'overdue', 'cancelled' => $expense->status,
                default => 'open',
            };
            DB::table('payables')->insert([
                'id' => (string) Str::uuid(),
                'company_id' => $expense->company_id,
                'expense_id' => $expense->id,
                'partner_id' => $expense->partner_id,
                'installment_number' => 1,
                'due_date' => $expense->due_date ?? $expense->expense_date,
                'currency' => $expense->currency,
                'amount' => $expense->total,
                'paid_amount' => $expense->paid_amount,
                'credit_amount' => $expense->status === 'cancelled'
                    ? max(0, round((float) $expense->total - (float) $expense->paid_amount, 2))
                    : 0,
                'balance' => $expense->status === 'cancelled' ? 0 : $expense->balance,
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    private function createPostgresConstraints(): void
    {
        DB::statement("ALTER TABLE partner_roles ADD CONSTRAINT partner_roles_role_valid CHECK (role IN ('customer', 'supplier'))");
        DB::statement("ALTER TABLE purchases ADD CONSTRAINT purchases_status_valid CHECK (status IN ('draft', 'received', 'partially_returned', 'returned', 'cancelled'))");
        DB::statement('ALTER TABLE purchase_items ADD CONSTRAINT purchase_items_amounts_valid CHECK (quantity > 0 AND returned_quantity >= 0 AND returned_quantity <= quantity AND unit_cost >= 0 AND discount >= 0 AND subtotal >= 0 AND tax_total >= 0 AND total >= 0)');
        DB::statement('ALTER TABLE purchase_return_items ADD CONSTRAINT purchase_return_items_amounts_valid CHECK (quantity > 0 AND unit_cost >= 0 AND total >= 0)');
        DB::statement('ALTER TABLE payables ADD CONSTRAINT payables_source_valid CHECK ((purchase_id IS NOT NULL)::int + (expense_id IS NOT NULL)::int = 1)');
        DB::statement('ALTER TABLE payables ADD CONSTRAINT payables_amounts_valid CHECK (amount > 0 AND paid_amount >= 0 AND credit_amount >= 0 AND balance >= 0 AND paid_amount + credit_amount + balance = amount)');
        DB::statement("ALTER TABLE payables ADD CONSTRAINT payables_status_valid CHECK (status IN ('open', 'partial', 'paid', 'overdue', 'cancelled'))");
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_direction_valid CHECK (direction IN ('inbound', 'outbound'))");
        DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_target_valid CHECK ((receivable_id IS NOT NULL)::int + (payable_id IS NOT NULL)::int = 1)');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_entry_type_valid');
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_entry_type_valid CHECK (entry_type IN ('receipt', 'disbursement', 'reversal'))");

        foreach ([
            ['partner_roles', 'partner_roles_tenant_partner_fk', '(company_id, partner_id)', 'partners (company_id, id)', 'ON DELETE CASCADE'],
            ['purchases', 'purchases_tenant_supplier_fk', '(company_id, supplier_id)', 'partners (company_id, id)', 'ON DELETE RESTRICT'],
            ['purchases', 'purchases_tenant_warehouse_fk', '(company_id, warehouse_id)', 'warehouses (company_id, id)', 'ON DELETE SET NULL (warehouse_id)'],
            ['purchase_items', 'purchase_items_tenant_purchase_fk', '(company_id, purchase_id)', 'purchases (company_id, id)', 'ON DELETE CASCADE'],
            ['purchase_items', 'purchase_items_tenant_product_fk', '(company_id, product_id)', 'products (company_id, id)', 'ON DELETE SET NULL (product_id)'],
            ['purchase_items', 'purchase_items_tenant_tax_fk', '(company_id, tax_id)', 'taxes (company_id, id)', 'ON DELETE SET NULL (tax_id)'],
            ['purchase_items', 'purchase_items_tenant_warehouse_fk', '(company_id, warehouse_id)', 'warehouses (company_id, id)', 'ON DELETE SET NULL (warehouse_id)'],
            ['purchase_returns', 'purchase_returns_tenant_purchase_fk', '(company_id, purchase_id)', 'purchases (company_id, id)', 'ON DELETE RESTRICT'],
            ['purchase_return_items', 'purchase_return_items_tenant_return_fk', '(company_id, purchase_return_id)', 'purchase_returns (company_id, id)', 'ON DELETE CASCADE'],
            ['purchase_return_items', 'purchase_return_items_tenant_item_fk', '(company_id, purchase_item_id)', 'purchase_items (company_id, id)', 'ON DELETE RESTRICT'],
            ['purchase_attachments', 'purchase_attachments_tenant_purchase_fk', '(company_id, purchase_id)', 'purchases (company_id, id)', 'ON DELETE CASCADE'],
            ['payables', 'payables_tenant_purchase_fk', '(company_id, purchase_id)', 'purchases (company_id, id)', 'ON DELETE CASCADE'],
            ['payables', 'payables_tenant_expense_fk', '(company_id, expense_id)', 'expenses (company_id, id)', 'ON DELETE CASCADE'],
            ['payables', 'payables_tenant_partner_fk', '(company_id, partner_id)', 'partners (company_id, id)', 'ON DELETE RESTRICT'],
            ['payment_allocations', 'payment_allocations_tenant_payable_fk', '(company_id, payable_id)', 'payables (company_id, id)', 'ON DELETE RESTRICT'],
        ] as [$table, $name, $columns, $reference, $onDelete]) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY {$columns} REFERENCES {$reference} {$onDelete} NOT VALID");
            DB::statement("ALTER TABLE {$table} VALIDATE CONSTRAINT {$name}");
        }
    }

    /** @return list<array{string, string}> */
    private function postgresForeignKeys(): array
    {
        return [
            ['partner_roles', 'partner_roles_tenant_partner_fk'], ['purchases', 'purchases_tenant_supplier_fk'],
            ['purchases', 'purchases_tenant_warehouse_fk'], ['purchase_items', 'purchase_items_tenant_purchase_fk'],
            ['purchase_items', 'purchase_items_tenant_product_fk'], ['purchase_items', 'purchase_items_tenant_tax_fk'],
            ['purchase_items', 'purchase_items_tenant_warehouse_fk'], ['purchase_returns', 'purchase_returns_tenant_purchase_fk'],
            ['purchase_return_items', 'purchase_return_items_tenant_return_fk'], ['purchase_return_items', 'purchase_return_items_tenant_item_fk'],
            ['purchase_attachments', 'purchase_attachments_tenant_purchase_fk'], ['payables', 'payables_tenant_purchase_fk'],
            ['payables', 'payables_tenant_expense_fk'], ['payables', 'payables_tenant_partner_fk'],
            ['payment_allocations', 'payment_allocations_tenant_payable_fk'],
        ];
    }
};
