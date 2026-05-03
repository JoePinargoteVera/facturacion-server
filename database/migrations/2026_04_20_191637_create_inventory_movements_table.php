<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('product_id');
            $table->uuid('warehouse_id')->nullable();

            $table->enum('type', ['in', 'out', 'adjustment']); // in | out | adjustment
            $table->decimal('quantity', 12, 2);
            $table->string('batch')->nullable();
            $table->string('reason')->nullable();

            $table->uuid('reference_id')->nullable();
            $table->string('reference_type')->nullable();

            $table->timestamp('movement_date')->default(DB::raw('CURRENT_TIMESTAMP'))->nullable();
            $table->timestamps();

            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            $table->foreign('warehouse_id')->references('id')->on('warehouses')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_movements');
    }
};
