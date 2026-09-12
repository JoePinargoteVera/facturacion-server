<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_portal_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('identification', 32)->unique();
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamp('email_verified_at')->nullable();
            $table->string('verification_token_hash', 64)->nullable()->unique();
            $table->timestamp('verification_expires_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        Schema::table('customer_portal_sessions', function (Blueprint $table): void {
            $table->foreignUuid('customer_portal_account_id')->nullable()->after('id')
                ->constrained('customer_portal_accounts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_portal_sessions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('customer_portal_account_id');
        });
        Schema::dropIfExists('customer_portal_accounts');
    }
};
