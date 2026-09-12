<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_portal_sessions', function (Blueprint $table): void {
            $table->string('refresh_token_hash', 64)->nullable()->unique();
            $table->timestamp('refresh_expires_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('customer_portal_sessions', function (Blueprint $table): void {
            $table->dropUnique(['refresh_token_hash']);
            $table->dropIndex(['refresh_expires_at']);
            $table->dropColumn(['refresh_token_hash', 'refresh_expires_at']);
        });
    }
};
