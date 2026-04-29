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
        Schema::create('document_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('document_id');

            $table->uuid('product_id')->nullable();

            $table->text('description');
            $table->decimal('quantity', 12, 2);
            $table->decimal('unit_price', 12, 2);

            $table->decimal('discount', 12, 2)->default(0);
            $table->uuid('tax_id')->nullable();

            $table->decimal('subtotal', 12, 2);
            $table->boolean('active')->default(true);

            $table->timestamps();

            $table->foreign('document_id')->references('id')->on('documents')->cascadeOnDelete();
            $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();
            $table->foreign('tax_id')->references('id')->on('taxes')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_items');
    }
};
