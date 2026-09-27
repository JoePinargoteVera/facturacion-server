<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('purchase_items')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->whereNotNull('purchase_items.product_id')
            ->select('purchases.company_id', 'purchase_items.product_id', 'purchases.supplier_id')
            ->distinct()
            ->orderBy('purchase_items.product_id')
            ->orderBy('purchases.supplier_id')
            ->chunk(500, function ($rows): void {
                DB::table('product_partner')->insertOrIgnore($rows->map(fn ($row): array => [
                    'id' => (string) Str::uuid(),
                    'company_id' => $row->company_id,
                    'product_id' => $row->product_id,
                    'partner_id' => $row->supplier_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])->all());
            });
    }

    public function down(): void {}
};
