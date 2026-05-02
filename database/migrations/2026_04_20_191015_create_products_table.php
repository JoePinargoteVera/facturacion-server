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
        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');

            $table->string('name');
            $table->text('description')->nullable();
            $table->string('sku')->nullable();
            $table->string('barcode')->nullable();

            $table->uuid('category_id')->nullable();
            

            // $table->decimal('price', 12, 2)->nullable();
            // $table->decimal('cost', 12, 2)->nullable();

            $table->enum('type', ['product', 'service'])->default('product');
            $table->boolean('active')->default(true);

            $table->decimal('default_discount_percent', 5, 2)->nullable();

            $table->uuid('tax_id')->nullable();
            $table->boolean('tax_included')->default(false);

            $table->json('metadata')->nullable();

            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('category_id')->references('id')->on('categories')->nullOnDelete();
            $table->foreign('tax_id')->references('id')->on('taxes')->nullOnDelete();

            $table->index('company_id', 'sku');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
