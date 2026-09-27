<?php

declare(strict_types=1);

use Brick\Math\BigDecimal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('inventories')
            ->join('products', 'products.id', '=', 'inventories.product_id')
            ->where('products.track_batches', true)
            ->where('inventories.stock', '>', 0)
            ->whereNotNull('inventories.warehouse_id')
            ->select('inventories.id', 'inventories.company_id', 'inventories.product_id',
                'inventories.warehouse_id', 'inventories.stock')
            ->orderBy('inventories.id')
            ->chunk(500, function ($rows): void {
                foreach ($rows as $row) {
                    $recorded = DB::table('inventory_lots')
                        ->where('product_id', $row->product_id)
                        ->where('warehouse_id', $row->warehouse_id)
                        ->sum('quantity');
                    $missing = BigDecimal::of((string) $row->stock)->minus((string) $recorded);
                    if (! $missing->isPositive()) {
                        continue;
                    }
                    DB::table('inventory_lots')->insert([
                        'id' => (string) Str::uuid(),
                        'company_id' => $row->company_id,
                        'product_id' => $row->product_id,
                        'warehouse_id' => $row->warehouse_id,
                        'batch_code' => 'LEGACY-'.$row->id,
                        'expires_on' => null,
                        'quantity' => (string) $missing,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    public function down(): void {}
};
