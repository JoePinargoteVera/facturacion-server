<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sri_processes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('document_id')->unique();
            $table->string('state', 24)->default('queued');
            $table->string('stage', 40)->default('queued');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('reception_accepted_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('document_id')->references('id')->on('documents')->cascadeOnDelete();
            $table->index(['company_id', 'state', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sri_processes');
    }
};
