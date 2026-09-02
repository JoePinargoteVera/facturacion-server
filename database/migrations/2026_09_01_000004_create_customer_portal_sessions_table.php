<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_portal_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('identification', 32);
            $table->string('email');
            $table->string('verification_token_hash', 64)->unique();
            $table->string('access_token_hash', 64)->nullable()->unique();
            $table->timestamp('verification_expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('session_expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index(['identification', 'email']);
            $table->index('session_expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_portal_sessions');
    }
};
