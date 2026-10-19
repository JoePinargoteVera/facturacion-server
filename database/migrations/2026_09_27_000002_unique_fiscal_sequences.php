<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sequences', function (Blueprint $table): void {
            $table->unique(
                ['company_id', 'document_type', 'establishment', 'emission_point'],
                'sequences_fiscal_series_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('sequences', function (Blueprint $table): void {
            $table->dropUnique('sequences_fiscal_series_unique');
        });
    }
};
