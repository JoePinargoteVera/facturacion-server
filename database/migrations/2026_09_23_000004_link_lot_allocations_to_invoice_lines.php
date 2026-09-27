<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_lot_movements', function (Blueprint $table): void {
            $table->uuid('document_item_id')->nullable()->index();
            $table->foreign('document_item_id')->references('id')->on('document_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_lot_movements', function (Blueprint $table): void {
            $table->dropForeign(['document_item_id']);
            $table->dropColumn('document_item_id');
        });
    }
};
