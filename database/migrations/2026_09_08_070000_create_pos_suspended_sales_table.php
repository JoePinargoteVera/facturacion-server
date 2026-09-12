<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_suspended_sales', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('cash_session_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('cash_register_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('partner_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_final_consumer')->default(true);
            $table->json('items');
            $table->decimal('total', 14, 2)->default(0);
            $table->string('note')->nullable();
            $table->timestamp('parked_at');
            $table->timestamps();
            $table->index(['company_id', 'parked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_suspended_sales');
    }
};
