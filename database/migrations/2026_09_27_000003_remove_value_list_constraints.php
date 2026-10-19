<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<string, list<string>> */
    private const CONSTRAINTS = [
        'cash_movements' => ['cash_movements_direction_valid', 'cash_movements_type_valid'],
        'cash_sessions' => ['cash_sessions_status_valid'],
        'document_print_events' => ['document_prints_kind_valid', 'document_prints_width_valid'],
        'documents' => ['documents_status_check', 'documents_type_check'],
        'inventory_movements' => ['inventory_movements_type_check'],
        'partner_roles' => ['partner_roles_role_valid'],
        'partners' => ['partners_identification_type_check', 'partners_type_check'],
        'payables' => ['payables_status_valid'],
        'payment_allocations' => ['payment_allocations_entry_type_valid'],
        'payment_methods' => ['payment_methods_type_valid'],
        'payments' => ['payments_direction_valid', 'payments_entry_type_valid'],
        'pos_refunds' => ['pos_refunds_fiscal_valid', 'pos_refunds_status_valid'],
        'product_prices' => ['product_prices_type_check'],
        'products' => ['products_type_check'],
        'purchases' => ['purchases_status_valid'],
        'receivables' => ['receivables_status_valid'],
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::CONSTRAINTS as $table => $constraints) {
            foreach ($constraints as $constraint) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$constraint}");
            }
        }
    }

    public function down(): void
    {
        // Las listas viven en config/allowed_values.php y pueden ampliarse sin cambiar el esquema.
    }
};
