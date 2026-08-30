<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->decimal('discount_total', 18, 2)->default(0)->after('status');
            $table->decimal('subtotal', 18, 2)->default(0)->change();
            $table->decimal('tax_total', 18, 2)->default(0)->change();
            $table->decimal('total', 18, 2)->default(0)->change();
        });

        Schema::table('document_items', function (Blueprint $table): void {
            $table->decimal('quantity', 18, 6)->change();
            $table->decimal('source_unit_price', 18, 6)->nullable()->after('quantity');
            $table->decimal('source_discount', 18, 2)->nullable()->after('source_unit_price');
            $table->boolean('tax_included')->default(false)->after('source_discount');
            $table->decimal('unit_price', 18, 6)->change();
            $table->decimal('discount', 18, 2)->default(0)->change();
            $table->decimal('subtotal', 18, 2)->change();
            $table->decimal('tax_rate', 7, 4)->nullable()->after('subtotal');
            $table->decimal('tax_amount', 18, 2)->nullable()->after('tax_rate');
            $table->decimal('total', 18, 2)->nullable()->after('tax_amount');
        });

        DB::table('document_items')->update([
            'source_unit_price' => DB::raw('unit_price'),
            'source_discount' => DB::raw('discount'),
        ]);

        DB::statement('UPDATE document_items SET tax_rate = COALESCE((SELECT percentage FROM taxes WHERE taxes.id = document_items.tax_id), 0)');
        DB::statement('UPDATE document_items SET tax_amount = ROUND(subtotal * tax_rate / 100, 2), total = subtotal + ROUND(subtotal * tax_rate / 100, 2)');
        DB::statement('UPDATE documents SET discount_total = COALESCE((SELECT SUM(discount) FROM document_items WHERE document_items.document_id = documents.id), 0)');

        Schema::table('document_items', function (Blueprint $table): void {
            $table->decimal('tax_rate', 7, 4)->default(0)->nullable(false)->change();
            $table->decimal('tax_amount', 18, 2)->default(0)->nullable(false)->change();
            $table->decimal('total', 18, 2)->default(0)->nullable(false)->change();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE document_items ADD CONSTRAINT document_items_quantity_positive CHECK (quantity > 0)');
            DB::statement('ALTER TABLE document_items ADD CONSTRAINT document_items_amounts_nonnegative CHECK (unit_price >= 0 AND discount >= 0 AND subtotal >= 0 AND (tax_amount IS NULL OR tax_amount >= 0) AND (total IS NULL OR total >= 0))');
            DB::statement('ALTER TABLE document_items ADD CONSTRAINT document_items_tax_rate_valid CHECK (tax_rate IS NULL OR (tax_rate >= 0 AND tax_rate <= 100))');
            DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_totals_nonnegative CHECK (discount_total >= 0 AND subtotal >= 0 AND tax_total >= 0 AND total >= 0)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE document_items DROP CONSTRAINT IF EXISTS document_items_quantity_positive');
            DB::statement('ALTER TABLE document_items DROP CONSTRAINT IF EXISTS document_items_amounts_nonnegative');
            DB::statement('ALTER TABLE document_items DROP CONSTRAINT IF EXISTS document_items_tax_rate_valid');
            DB::statement('ALTER TABLE documents DROP CONSTRAINT IF EXISTS documents_totals_nonnegative');
        }

        Schema::table('document_items', function (Blueprint $table): void {
            $table->dropColumn([
                'source_unit_price',
                'source_discount',
                'tax_included',
                'tax_rate',
                'tax_amount',
                'total',
            ]);
            $table->decimal('quantity', 12, 2)->change();
            $table->decimal('unit_price', 12, 2)->change();
            $table->decimal('discount', 12, 2)->default(0)->change();
            $table->decimal('subtotal', 12, 2)->change();
        });

        Schema::table('documents', function (Blueprint $table): void {
            $table->dropColumn('discount_total');
            $table->decimal('subtotal', 12, 2)->default(0)->change();
            $table->decimal('tax_total', 12, 2)->default(0)->change();
            $table->decimal('total', 12, 2)->default(0)->change();
        });
    }
};
