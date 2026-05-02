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
        Schema::create('documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');

            $table->enum('type', ['invoice', 'credit_note', 'debit_note'])->default('invoice');
            $table->string('number');
            $table->string('access_key')->nullable();

            $table->uuid('partner_id')->nullable();

            $table->date('issue_date');
            $table->string('status')->default('draft');

            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('tax_total', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);

            $table->string('currency', 5)->default('USD');

            $table->string('sri_status')->nullable();
            $table->json('sri_response')->nullable();
            $table->timestamp('sri_authorization_date')->nullable();


            $table->timestamps();

            $table->unique(['company_id', 'type', 'number']);

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('partner_id')->references('id')->on('partners')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
