<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->json('issued_snapshot')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->uuid('issued_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->uuid('cancelled_by')->nullable();
            $table->text('cancellation_reason')->nullable();

            $table->foreign('issued_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('cancelled_by')->references('id')->on('users')->nullOnDelete();
        });

        DB::table('documents')
            ->whereIn('status', ['issued', 'authorized', 'rejected'])
            ->whereNull('issued_at')
            ->update(['issued_at' => DB::raw('COALESCE(updated_at, created_at)')]);

        $this->backfillIssuedSnapshots();

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_status_check CHECK (status IN ('draft', 'issued', 'authorized', 'rejected', 'cancelled'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE documents DROP CONSTRAINT IF EXISTS documents_status_check');
        }

        Schema::table('documents', function (Blueprint $table): void {
            $table->dropForeign(['issued_by']);
            $table->dropForeign(['cancelled_by']);
            $table->dropColumn([
                'issued_snapshot', 'issued_at', 'issued_by', 'cancelled_at', 'cancelled_by', 'cancellation_reason',
            ]);
        });
    }

    private function backfillIssuedSnapshots(): void
    {
        DB::table('documents')
            ->whereIn('status', ['issued', 'authorized', 'rejected'])
            ->whereNull('issued_snapshot')
            ->orderBy('id')
            ->chunkById(100, function ($documents): void {
                foreach ($documents as $document) {
                    $company = DB::table('companies')->where('id', $document->company_id)->first();
                    $partner = $document->partner_id
                        ? DB::table('partners')->where('id', $document->partner_id)->first()
                        : null;

                    $items = DB::table('document_items')
                        ->where('document_id', $document->id)
                        ->orderBy('created_at')
                        ->get()
                        ->map(function ($item): array {
                            $product = $item->product_id
                                ? DB::table('products')->where('id', $item->product_id)->first()
                                : null;
                            $tax = $item->tax_id
                                ? DB::table('taxes')->where('id', $item->tax_id)->first()
                                : null;

                            return [
                                ...$this->pick($item, [
                                    'id', 'document_id', 'product_id', 'tax_id', 'description', 'quantity',
                                    'source_unit_price', 'source_discount', 'tax_included', 'unit_price', 'discount',
                                    'subtotal', 'tax_rate', 'tax_amount', 'total',
                                ]),
                                'product' => $this->pick($product, ['id', 'name', 'description', 'sku', 'type']),
                                'tax' => $this->pick($tax, ['id', 'name', 'percentage', 'sri_code']),
                            ];
                        })
                        ->values()
                        ->all();

                    $snapshot = [
                        'version' => 1,
                        'captured_at' => $document->issued_at ?? $document->updated_at ?? $document->created_at,
                        'document' => $this->pick($document, [
                            'id', 'company_id', 'partner_id', 'type', 'number', 'access_key', 'establishment',
                            'emission_point', 'issue_date', 'discount_total', 'subtotal', 'tax_total', 'total', 'currency',
                        ]),
                        'company' => $this->pick($company, [
                            'id', 'name', 'trade_name', 'ruc', 'email', 'phone', 'address', 'environment',
                        ]),
                        'partner' => $this->pick($partner, [
                            'id', 'company_id', 'type', 'name', 'identification_type', 'identification',
                            'email', 'phone', 'address',
                        ]),
                        'items' => $items,
                    ];

                    DB::table('documents')->where('id', $document->id)->update([
                        'issued_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]);
                }
            }, 'id');
    }

    /** @param list<string> $keys
     * @return array<string, mixed>|null
     */
    private function pick(?object $record, array $keys): ?array
    {
        if ($record === null) {
            return null;
        }

        $attributes = (array) $record;

        return array_intersect_key($attributes, array_flip($keys));
    }
};
