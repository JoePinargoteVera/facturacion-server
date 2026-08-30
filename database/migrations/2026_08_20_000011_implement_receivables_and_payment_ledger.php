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
        Schema::table('documents', function (Blueprint $table): void {
            $table->unsignedInteger('payment_terms_days')->default(0);
            $table->date('due_date')->nullable();
            $table->json('payment_schedule')->nullable();
            $table->decimal('paid_amount', 18, 2)->default(0);
            $table->decimal('balance', 18, 2)->default(0);
            $table->string('payment_status', 20)->default('unpaid');
            $table->index(['company_id', 'payment_status', 'due_date'], 'documents_tenant_payment_due_idx');
        });

        DB::table('documents')->update([
            'due_date' => DB::raw('issue_date'),
            'balance' => DB::raw('total'),
            'payment_status' => DB::raw("CASE WHEN status = 'cancelled' THEN 'cancelled' ELSE 'unpaid' END"),
        ]);

        Schema::table('payments', function (Blueprint $table): void {
            $table->uuid('document_id')->nullable()->change();
            $table->decimal('amount', 18, 2)->change();
            $table->uuid('partner_id')->nullable();
            $table->uuid('batch_id')->nullable();
            $table->string('entry_type', 20)->default('receipt');
            $table->string('currency', 5)->default('USD');
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('reverses_payment_id')->nullable();

            $table->foreign('partner_id')->references('id')->on('partners')->nullOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['company_id', 'partner_id', 'payment_date'], 'payments_tenant_partner_date_idx');
            $table->index(['company_id', 'batch_id'], 'payments_tenant_batch_idx');
            $table->unique('reverses_payment_id', 'payments_reversal_once_unique');
        });

        DB::table('payments')->orderBy('id')->each(function (object $payment): void {
            $document = $payment->document_id
                ? DB::table('documents')->where('id', $payment->document_id)->first()
                : null;

            DB::table('payments')->where('id', $payment->id)->update([
                'partner_id' => $document?->partner_id,
                'currency' => $document?->currency ?? 'USD',
                'batch_id' => $payment->id,
            ]);
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->foreign('reverses_payment_id')->references('id')->on('payments')->restrictOnDelete();
        });

        Schema::create('receivables', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('document_id');
            $table->uuid('partner_id');
            $table->unsignedInteger('installment_number');
            $table->date('due_date');
            $table->decimal('amount', 18, 2);
            $table->decimal('paid_amount', 18, 2)->default(0);
            $table->decimal('balance', 18, 2);
            $table->string('status', 20)->default('open');
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('document_id')->references('id')->on('documents')->cascadeOnDelete();
            $table->foreign('partner_id')->references('id')->on('partners')->restrictOnDelete();
            $table->unique(['company_id', 'document_id', 'installment_number'], 'receivables_document_installment_unique');
            $table->index(['company_id', 'status', 'due_date'], 'receivables_tenant_status_due_idx');
            $table->index(['company_id', 'partner_id', 'due_date'], 'receivables_tenant_partner_due_idx');
        });

        Schema::create('payment_allocations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('payment_id');
            $table->uuid('receivable_id');
            $table->decimal('amount', 18, 2);
            $table->string('entry_type', 20)->default('application');
            $table->uuid('reverses_allocation_id')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('payment_id')->references('id')->on('payments')->restrictOnDelete();
            $table->foreign('receivable_id')->references('id')->on('receivables')->restrictOnDelete();
            $table->unique('reverses_allocation_id', 'payment_allocations_reversal_once_unique');
            $table->index(['company_id', 'receivable_id'], 'payment_allocations_tenant_receivable_idx');
        });

        Schema::table('payment_allocations', function (Blueprint $table): void {
            $table->foreign('reverses_allocation_id')->references('id')->on('payment_allocations')->restrictOnDelete();
        });

        $this->backfillReceivablesAndAllocations();

        if (DB::getDriverName() === 'pgsql') {
            $this->createPostgresConstraints();
        } else {
            Schema::table('payments', function (Blueprint $table): void {
                $table->unique(['company_id', 'id'], 'payments_tenant_id_unique');
            });
            Schema::table('receivables', function (Blueprint $table): void {
                $table->unique(['company_id', 'id'], 'receivables_tenant_id_unique');
            });
        }
    }

    public function down(): void
    {
        if (DB::table('payments')->whereNull('document_id')->exists()) {
            throw new RuntimeException('No se puede revertir la Fase 3 mientras existan cobros independientes de una factura.');
        }

        if (DB::getDriverName() === 'pgsql') {
            foreach ([
                ['payment_allocations', 'payment_allocations_tenant_payment_fk'],
                ['payment_allocations', 'payment_allocations_tenant_receivable_fk'],
                ['receivables', 'receivables_tenant_document_fk'],
                ['receivables', 'receivables_tenant_partner_fk'],
                ['payments', 'payments_tenant_partner_fk'],
            ] as [$table, $constraint]) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$constraint}");
            }
            DB::statement('ALTER TABLE payment_allocations DROP CONSTRAINT IF EXISTS payment_allocations_amount_positive');
            DB::statement('ALTER TABLE payment_allocations DROP CONSTRAINT IF EXISTS payment_allocations_entry_type_valid');
            DB::statement('ALTER TABLE receivables DROP CONSTRAINT IF EXISTS receivables_amounts_valid');
            DB::statement('ALTER TABLE receivables DROP CONSTRAINT IF EXISTS receivables_status_valid');
            DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_amount_positive');
            DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_entry_type_valid');
            DB::statement('DROP INDEX IF EXISTS payments_tenant_id_unique');
            DB::statement('DROP INDEX IF EXISTS receivables_tenant_id_unique');
        }

        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('receivables');

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropForeign(['reverses_payment_id']);
            $table->dropForeign(['partner_id']);
            $table->dropForeign(['created_by']);
            $table->dropUnique('payments_reversal_once_unique');
            $table->dropIndex('payments_tenant_partner_date_idx');
            $table->dropIndex('payments_tenant_batch_idx');
            if (DB::getDriverName() !== 'pgsql') {
                $table->dropUnique('payments_tenant_id_unique');
            }
            $table->dropColumn([
                'partner_id', 'batch_id', 'entry_type', 'currency', 'notes', 'created_by', 'reverses_payment_id',
            ]);
            $table->decimal('amount', 12, 2)->change();
            $table->uuid('document_id')->nullable(false)->change();
        });

        Schema::table('documents', function (Blueprint $table): void {
            $table->dropIndex('documents_tenant_payment_due_idx');
            $table->dropColumn([
                'payment_terms_days', 'due_date', 'payment_schedule', 'paid_amount', 'balance', 'payment_status',
            ]);
        });
    }

    private function backfillReceivablesAndAllocations(): void
    {
        DB::table('documents')
            ->where('type', 'invoice')
            ->whereNotNull('partner_id')
            ->whereIn('status', ['issued', 'authorized', 'rejected'])
            ->orderBy('id')
            ->each(function (object $document): void {
                $receivableId = (string) Str::uuid();
                $total = round((float) $document->total, 2);
                if ($total <= 0) {
                    return;
                }
                $remaining = $total;

                DB::table('receivables')->insert([
                    'id' => $receivableId,
                    'company_id' => $document->company_id,
                    'document_id' => $document->id,
                    'partner_id' => $document->partner_id,
                    'installment_number' => 1,
                    'due_date' => $document->due_date ?? $document->issue_date,
                    'amount' => $total,
                    'paid_amount' => 0,
                    'balance' => $total,
                    'status' => 'open',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $paid = 0.0;
                DB::table('payments')
                    ->where('document_id', $document->id)
                    ->orderBy('payment_date')
                    ->orderBy('id')
                    ->each(function (object $payment) use ($document, $receivableId, &$remaining, &$paid): void {
                        $applied = min($remaining, round((float) $payment->amount, 2));
                        if ($applied <= 0) {
                            return;
                        }

                        DB::table('payment_allocations')->insert([
                            'id' => (string) Str::uuid(),
                            'company_id' => $document->company_id,
                            'payment_id' => $payment->id,
                            'receivable_id' => $receivableId,
                            'amount' => $applied,
                            'entry_type' => 'application',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $remaining = round($remaining - $applied, 2);
                        $paid = round($paid + $applied, 2);
                    });

                $status = $remaining <= 0 ? 'paid' : ($paid > 0 ? 'partial' : 'open');
                DB::table('receivables')->where('id', $receivableId)->update([
                    'paid_amount' => $paid,
                    'balance' => max(0, $remaining),
                    'status' => $status,
                ]);
                DB::table('documents')->where('id', $document->id)->update([
                    'paid_amount' => $paid,
                    'balance' => max(0, $remaining),
                    'payment_status' => $status === 'open' ? 'unpaid' : $status,
                ]);
            });
    }

    private function createPostgresConstraints(): void
    {
        DB::statement('CREATE UNIQUE INDEX payments_tenant_id_unique ON payments (company_id, id)');
        DB::statement('CREATE UNIQUE INDEX receivables_tenant_id_unique ON receivables (company_id, id)');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_amount_positive CHECK (amount > 0)');
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_entry_type_valid CHECK (entry_type IN ('receipt', 'reversal'))");
        DB::statement('ALTER TABLE receivables ADD CONSTRAINT receivables_amounts_valid CHECK (amount > 0 AND paid_amount >= 0 AND balance >= 0 AND paid_amount <= amount AND balance <= amount)');
        DB::statement("ALTER TABLE receivables ADD CONSTRAINT receivables_status_valid CHECK (status IN ('open', 'partial', 'paid', 'overdue', 'cancelled'))");
        DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_amount_positive CHECK (amount > 0)');
        DB::statement("ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_entry_type_valid CHECK (entry_type IN ('application', 'reversal'))");

        foreach ([
            ['payments', 'payments_tenant_partner_fk', '(company_id, partner_id)', 'partners (company_id, id)', 'ON DELETE SET NULL (partner_id)'],
            ['receivables', 'receivables_tenant_document_fk', '(company_id, document_id)', 'documents (company_id, id)', 'ON DELETE CASCADE'],
            ['receivables', 'receivables_tenant_partner_fk', '(company_id, partner_id)', 'partners (company_id, id)', 'ON DELETE RESTRICT'],
            ['payment_allocations', 'payment_allocations_tenant_payment_fk', '(company_id, payment_id)', 'payments (company_id, id)', 'ON DELETE RESTRICT'],
            ['payment_allocations', 'payment_allocations_tenant_receivable_fk', '(company_id, receivable_id)', 'receivables (company_id, id)', 'ON DELETE RESTRICT'],
        ] as [$table, $name, $columns, $reference, $onDelete]) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY {$columns} REFERENCES {$reference} {$onDelete} NOT VALID");
            DB::statement("ALTER TABLE {$table} VALIDATE CONSTRAINT {$name}");
        }
    }
};
