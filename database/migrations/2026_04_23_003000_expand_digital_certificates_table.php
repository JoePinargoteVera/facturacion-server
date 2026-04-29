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
        Schema::table('digital_certificates', function (Blueprint $table) {
            $table->string('alias')->nullable()->after('password_encrypted');
            $table->string('keystore_type', 50)->default('pkcs12')->after('alias');
            $table->text('key_password_encrypted')->nullable()->after('keystore_type');
            $table->boolean('full_chain')->default(true)->after('key_password_encrypted');
            $table->boolean('is_active')->default(true)->after('full_chain');

            $table->index(['company_id', 'is_active'], 'digital_certificates_company_active_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('digital_certificates', function (Blueprint $table) {
            $table->dropIndex('digital_certificates_company_active_idx');
            $table->dropColumn([
                'alias',
                'keystore_type',
                'key_password_encrypted',
                'full_chain',
                'is_active',
            ]);
        });
    }
};
