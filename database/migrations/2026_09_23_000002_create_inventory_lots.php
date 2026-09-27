<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_lots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('product_id');
            $table->uuid('warehouse_id');
            $table->string('batch_code', 100);
            $table->date('expires_on')->nullable();
            $table->decimal('quantity', 18, 6)->default(0);
            $table->timestamps();
            $table->unique(['product_id', 'warehouse_id', 'batch_code'], 'inventory_lots_unique');
            $table->index(['company_id', 'product_id', 'warehouse_id', 'expires_on'], 'inventory_lots_fefo_idx');
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('product_id')->references('id')->on('products')->restrictOnDelete();
            $table->foreign('warehouse_id')->references('id')->on('warehouses')->restrictOnDelete();
        });

        Schema::create('inventory_lot_movements', function (Blueprint $table): void {
            $table->id();
            $table->uuid('inventory_movement_id');
            $table->uuid('inventory_lot_id');
            $table->decimal('quantity', 18, 6);
            $table->string('direction', 3);
            $table->foreign('inventory_movement_id')->references('id')->on('inventory_movements')->cascadeOnDelete();
            $table->foreign('inventory_lot_id')->references('id')->on('inventory_lots')->restrictOnDelete();
            $table->index(['inventory_lot_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_lot_movements');
        Schema::dropIfExists('inventory_lots');
    }
};
