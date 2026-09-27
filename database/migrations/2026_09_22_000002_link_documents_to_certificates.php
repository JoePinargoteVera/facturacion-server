<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->uuid('certificate_id')->nullable()->after('company_id');
            $table->foreign('certificate_id')
                ->references('id')
                ->on('digital_certificates')
                ->nullOnDelete();
            $table->index(['company_id', 'certificate_id'], 'documents_company_certificate_idx');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->dropForeign(['certificate_id']);
            $table->dropIndex('documents_company_certificate_idx');
            $table->dropColumn('certificate_id');
        });
    }
};