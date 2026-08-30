<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->timestamp('inventory_reversed_at')->nullable()->after('inventory_applied_at');
        });

        Schema::table('inventories', function (Blueprint $table): void {
            $table->decimal('average_unit_cost', 18, 6)->default(0);
            $table->decimal('inventory_value', 18, 2)->default(0);
            $table->boolean('cost_is_estimated')->default(false);
            $table->timestamp('cost_calculated_at')->nullable();
        });

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->decimal('unit_cost', 18, 6)->nullable();
            $table->decimal('cost_total', 18, 2)->nullable();
            $table->integer('quantity_before')->nullable();
            $table->integer('quantity_after')->nullable();
            $table->string('cost_source', 40)->nullable();
            $table->boolean('cost_is_estimated')->default(false);
            $table->index(['product_id', 'movement_date'], 'inventory_movements_product_cost_date_idx');
        });

        Schema::table('document_items', function (Blueprint $table): void {
            $table->decimal('unit_cost_snapshot', 18, 6)->nullable();
            $table->decimal('cost_total_snapshot', 18, 2)->nullable();
            $table->string('cost_snapshot_source', 40)->nullable();
            $table->boolean('cost_snapshot_estimated')->default(false);
            $table->timestamp('cost_snapshot_at')->nullable();
            $table->index(['product_id', 'cost_snapshot_at'], 'document_items_product_cost_snapshot_idx');
        });

        $latestCosts = DB::table('product_costs')
            ->orderByDesc('effective_from')
            ->orderByDesc('created_at')
            ->get()
            ->unique('product_id')
            ->pluck('cost', 'product_id');

        DB::table('inventories')->orderBy('id')->each(function (object $inventory) use ($latestCosts): void {
            $cost = (float) ($latestCosts[$inventory->product_id] ?? 0);
            DB::table('inventories')->where('id', $inventory->id)->update([
                'average_unit_cost' => number_format($cost, 6, '.', ''),
                'inventory_value' => number_format(((int) $inventory->stock) * $cost, 2, '.', ''),
                'cost_is_estimated' => (int) $inventory->stock > 0,
                'cost_calculated_at' => now(),
            ]);
        });

        DB::table('inventory_movements')->orderBy('id')->each(function (object $movement) use ($latestCosts): void {
            $cost = (float) ($latestCosts[$movement->product_id] ?? 0);
            DB::table('inventory_movements')->where('id', $movement->id)->update([
                'unit_cost' => number_format($cost, 6, '.', ''),
                'cost_total' => number_format(((float) $movement->quantity) * $cost, 2, '.', ''),
                'cost_source' => 'legacy_product_cost',
                'cost_is_estimated' => true,
            ]);
        });

        DB::table('document_items')
            ->join('documents', 'documents.id', '=', 'document_items.document_id')
            ->whereNotNull('document_items.product_id')
            ->where(function ($query): void {
                $query->whereNotNull('documents.inventory_applied_at')
                    ->orWhere('documents.status', '!=', 'draft');
            })
            ->select('document_items.id', 'document_items.product_id', 'document_items.quantity')
            ->orderBy('document_items.id')
            ->get()
            ->each(function (object $item) use ($latestCosts): void {
                $cost = (float) ($latestCosts[$item->product_id] ?? 0);
                DB::table('document_items')->where('id', $item->id)->update([
                    'unit_cost_snapshot' => number_format($cost, 6, '.', ''),
                    'cost_total_snapshot' => number_format(((float) $item->quantity) * $cost, 2, '.', ''),
                    'cost_snapshot_source' => 'legacy_product_cost',
                    'cost_snapshot_estimated' => true,
                    'cost_snapshot_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->dropColumn('inventory_reversed_at');
        });

        Schema::table('document_items', function (Blueprint $table): void {
            $table->dropIndex('document_items_product_cost_snapshot_idx');
            $table->dropColumn([
                'unit_cost_snapshot', 'cost_total_snapshot', 'cost_snapshot_source',
                'cost_snapshot_estimated', 'cost_snapshot_at',
            ]);
        });

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropIndex('inventory_movements_product_cost_date_idx');
            $table->dropColumn([
                'unit_cost', 'cost_total', 'quantity_before', 'quantity_after',
                'cost_source', 'cost_is_estimated',
            ]);
        });

        Schema::table('inventories', function (Blueprint $table): void {
            $table->dropColumn(['average_unit_cost', 'inventory_value', 'cost_is_estimated', 'cost_calculated_at']);
        });
    }
};
