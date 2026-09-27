<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('digital_certificates', function (Blueprint $table): void {
            $table->string('storage_file_id')->nullable()->after('file');
            $table->string('fingerprint', 128)->nullable()->after('storage_file_id');
            $table->string('serial_number', 255)->nullable()->after('fingerprint');
            $table->json('subject')->nullable()->after('serial_number');
            $table->json('issuer')->nullable()->after('subject');
            $table->timestamp('issued_at')->nullable()->after('issuer');
            $table->uuid('created_by')->nullable()->after('issued_at');
            $table->index(['company_id', 'fingerprint'], 'digital_certificates_company_fingerprint_idx');
        });

        Schema::table('digital_certificates', function (Blueprint $table): void {
            $table->binary('file')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('digital_certificates', function (Blueprint $table): void {
            $table->dropIndex('digital_certificates_company_fingerprint_idx');
            $table->dropColumn([
                'storage_file_id',
                'fingerprint',
                'serial_number',
                'subject',
                'issuer',
                'issued_at',
                'created_by',
            ]);
        });
    }
};