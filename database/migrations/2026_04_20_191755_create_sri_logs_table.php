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
        Schema::create('sri_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('document_id');

            $table->string('step');
            $table->longText('request')->nullable();
            $table->longText('response')->nullable();
            $table->boolean('active')->default(true);
            $table->string('status')->nullable();

            $table->timestamps();

            $table->foreign('document_id')->references('id')->on('documents')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sri_logs');
    }
};
