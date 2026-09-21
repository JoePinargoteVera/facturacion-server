<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->uuid('production_order_id')->nullable();
            $table->foreign('production_order_id')->references('id')->on('production_orders')->cascadeOnDelete();
            $table->index(['company_id','production_order_id'], 'inventory_movements_tenant_production_order_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->dropForeign('production_order_id');
            $table->dropIndex('inventory_movements_tenant_production_order_idx');
            $table->dropColumn('production_order_id');
        });
    }
};
