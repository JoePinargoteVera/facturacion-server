<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Company;
use App\Models\DigitalCertificate;
use App\Models\Document;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Partner;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Sequence;
use App\Models\Tax;
use App\Services\PromotionService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

class SerializedData
{
    public static function serializeCompany(Company $company): array
    {
        return [
            'id' => $company->id,
            'name' => $company->name,
            'trade_name' => $company->trade_name,
            'ruc' => $company->ruc,
            'email' => $company->email,
            'phone' => $company->phone,
            'address' => $company->address,
            'environment' => $company->environment,
            'allow_credit_sales' => (bool) $company->allow_credit_sales,
            'created_at' => optional($company->created_at)->toDateTimeString(),
            'updated_at' => optional($company->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializePartner(Partner $partner): array
    {
        $partner->loadMissing('roles');
        $roles = $partner->roles->where('active', true)->pluck('role')->values()->all();

        return [
            'id' => $partner->id,
            'company_id' => $partner->company_id,
            'type' => $partner->type,
            'roles' => $roles,
            'name' => $partner->name,
            'identification_type' => $partner->identification_type,
            'identification' => $partner->identification,
            'email' => $partner->email,
            'phone' => $partner->phone,
            'address' => $partner->address,
            'active' => (bool) $partner->active,
            'created_at' => optional($partner->created_at)->toDateTimeString(),
            'updated_at' => optional($partner->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeTax(Tax $tax): array
    {
        return [
            'id' => $tax->id,
            'company_id' => $tax->company_id,
            'name' => $tax->name,
            'percentage' => (float) $tax->percentage,
            'sri_code' => $tax->sri_code,
            'active' => (bool) $tax->active,
            'created_at' => optional($tax->created_at)->toDateTimeString(),
            'updated_at' => optional($tax->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeProduct(Product $product): array
    {
        return [
            'id' => $product->id,
            'company_id' => $product->company_id,
            'name' => $product->name,
            'description' => $product->description,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'category_id' => $product->category_id,
            'category_name' => $product->category?->name,
            'type' => $product->type,
            'base_unit_id' => $product->base_unit_id,
            'base_unit' => $product->baseUnit ? [
                'id' => $product->baseUnit->id,
                'code' => $product->baseUnit->code,
                'name' => $product->baseUnit->name,
                'symbol' => $product->baseUnit->symbol,
                'dimension' => $product->baseUnit->dimension,
                'decimal_precision' => (int) $product->baseUnit->decimal_precision,
            ] : null,
            'track_inventory' => (bool) $product->track_inventory,
            'minimum_stock' => (string) ($product->minimum_stock ?? '0.000000'),
            'allow_fractional_quantity' => (bool) $product->allow_fractional_quantity,
            'track_batches' => (bool) $product->track_batches,
            'track_expiration' => (bool) $product->track_expiration,
            'track_serial_numbers' => (bool) $product->track_serial_numbers,
            'supplier_ids' => $product->relationLoaded('suppliers')
                ? $product->suppliers->pluck('id')->values()->all() : [],
            'active' => (bool) $product->active,
            'default_discount_percent' => $product->default_discount_percent !== null
                ? (float) $product->default_discount_percent
                : null,
            'promotions' => app(PromotionService::class)->advertisedForProduct($product),
            'tax_id' => $product->tax_id,
            'tax_included' => (bool) $product->tax_included,
            'price' => $product->latestPrice?->price !== null ? (string) $product->latestPrice->price : null,
            'cost' => $product->latestCost?->cost !== null ? (string) $product->latestCost->cost : null,
            'currency' => $product->latestPrice?->currency,
            'images' => $product->images->map(fn ($image) => [
                'id' => $image->id,
                'url' => $image->url,
                'alt_text' => $image->alt_text,
                'is_primary' => (bool) $image->is_primary,
                'sort_order' => (int) $image->sort_order,
            ])->values()->all(),
            'created_at' => optional($product->created_at)->toDateTimeString(),
            'updated_at' => optional($product->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeProductForSale(Product $product): array
    {
        $stock = BigDecimal::of((string) ($product->track_expiration
            ? ($product->saleable_lot_stock ?? 0)
            : ($product->stock_total ?? 0)))->toScale(6, RoundingMode::HalfUp);
        $reserved = BigDecimal::of((string) ($product->reserved_stock_total ?? 0))->toScale(6, RoundingMode::HalfUp);
        $available = $stock->minus($reserved);
        if ($available->isNegative()) {
            $available = BigDecimal::zero()->toScale(6);
        }

        return [
            'id' => $product->id,
            'category_id' => $product->category_id,
            'company_id' => $product->company_id,
            'name' => $product->name,
            'description' => $product->description,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'type' => $product->type,
            'active' => (bool) $product->active,
            'base_unit_id' => $product->base_unit_id,
            'base_unit' => $product->baseUnit ? [
                'id' => $product->baseUnit->id,
                'code' => $product->baseUnit->code,
                'name' => $product->baseUnit->name,
                'symbol' => $product->baseUnit->symbol,
                'dimension' => $product->baseUnit->dimension,
                'decimal_precision' => (int) $product->baseUnit->decimal_precision,
            ] : null,
            'track_inventory' => $product->tracksInventory(),
            'allow_fractional_quantity' => (bool) $product->allow_fractional_quantity,
            'track_batches' => (bool) $product->track_batches,
            'track_expiration' => (bool) $product->track_expiration,
            'track_serial_numbers' => (bool) $product->track_serial_numbers,
            'price' => $product->latestPrice?->price !== null ? (string) $product->latestPrice->price : null,
            'currency' => $product->latestPrice?->currency ?? 'USD',
            'tax_id' => $product->tax_id,
            'tax_included' => (bool) $product->tax_included,
            'tax' => $product->tax ? [
                'id' => $product->tax->id,
                'name' => $product->tax->name,
                'percentage' => (string) $product->tax->percentage,
                'sri_code' => $product->tax->sri_code,
            ] : null,
            'available_stock' => $product->tracksInventory() ? (string) $available : null,
            'primary_image' => $product->images->first() ? [
                'id' => $product->images->first()->id,
                'url' => $product->images->first()->url,
                'alt_text' => $product->images->first()->alt_text,
            ] : null,
        ];
    }

    public static function serializeSequence(Sequence $sequence): array
    {
        return [
            'id' => $sequence->id,
            'company_id' => $sequence->company_id,
            'document_type' => $sequence->document_type,
            'establishment' => $sequence->establishment,
            'emission_point' => $sequence->emission_point,
            'current_number' => (int) $sequence->current_number,
            'created_at' => optional($sequence->created_at)->toDateTimeString(),
            'updated_at' => optional($sequence->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeCertificate(DigitalCertificate $certificate): array
    {
        return [
            'id' => $certificate->id,
            'company_id' => $certificate->company_id,
            'alias' => $certificate->alias,
            'keystore_type' => $certificate->keystore_type,
            'fingerprint' => $certificate->fingerprint,
            'serial_number' => $certificate->serial_number,
            'subject' => $certificate->subject,
            'issuer' => $certificate->issuer,
            'issued_at' => optional($certificate->issued_at)->toDateTimeString(),
            'full_chain' => (bool) $certificate->full_chain,
            'is_active' => (bool) $certificate->is_active,
            'expires_at' => optional($certificate->expires_at)->toDateString(),
            'created_at' => optional($certificate->created_at)->toDateTimeString(),
            'updated_at' => optional($certificate->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeCategory(Category $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'company_id' => $category->company_id,
            'description' => $category->description,
            'active' => $category->active,
            'products_count' => $category->products_count ?? 0,
            'created_at' => optional($category->created_at)->toDateTimeString(),
            'updated_at' => optional($category->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeDocument(Document $document): array
    {
        return [
            'id' => $document->id,
            'company_id' => $document->company_id,
            'partner_id' => $document->partner_id,
            'payment_method_id' => $document->payment_method_id,
            'sale_condition' => $document->sale_condition ?? 'cash',
            'payment_term_id' => $document->payment_term_id,
            'is_final_consumer' => (bool) $document->is_final_consumer,
            'type' => $document->type,
            'number' => $document->number,
            'authorization_number' => data_get(
                $document->sri_response,
                'RespuestaAutorizacionComprobante.autorizaciones.autorizacion.numeroAutorizacion'
            ),
            'establishment' => $document->establishment,
            'emission_point' => $document->emission_point,
            'access_key' => $document->access_key,
            'status' => $document->status,
            'sri_status' => $document->sri_status,
            'discount_total' => (float) ($document->discount_total ?? 0),
            'subtotal' => (float) $document->subtotal,
            'tax_total' => (float) $document->tax_total,
            'total' => (float) $document->total,
            'currency' => $document->currency,
            'issue_date' => optional($document->issue_date)->toDateString(),
            'payment_terms_days' => (int) ($document->payment_terms_days ?? 0),
            'due_date' => optional($document->due_date)->toDateString(),
            'payment_schedule' => $document->payment_schedule,
            'paid_amount' => (float) ($document->paid_amount ?? 0),
            'credited_amount' => (float) ($document->credited_amount ?? 0),
            'balance' => (float) ($document->balance ?? $document->total),
            'payment_status' => $document->payment_status ?? 'unpaid',
            'cash_register_id' => $document->cash_register_id,
            'cash_session_id' => $document->cash_session_id,
            'warehouse_id' => $document->warehouse_id,
            'is_pos' => (bool) $document->is_pos,
            'pos_status' => $document->pos_status,
            'pos_reference' => $document->pos_reference,
            'parked_at' => optional($document->parked_at)->toDateTimeString(),
            'sri_authorization_date' => optional($document->sri_authorization_date)->toDateTimeString(),
            'issued_at' => optional($document->issued_at)->toDateTimeString(),
            'inventory_applied_at' => optional($document->inventory_applied_at)->toDateTimeString(),
            'inventory_reversed_at' => optional($document->inventory_reversed_at)->toDateTimeString(),
            'issued_by' => $document->issued_by,
            'seller' => $document->relationLoaded('issuedBy') && $document->issuedBy ? [
                'id' => $document->issuedBy->id,
                'name' => $document->issuedBy->name,
                'email' => $document->issuedBy->email,
            ] : null,
            'transaction_at' => $document->relationLoaded('payments') && $document->payments->isNotEmpty()
                ? optional($document->payments->min('payment_date'))->toDateTimeString()
                : optional($document->issued_at ?? $document->created_at)->toDateTimeString(),
            'cancelled_at' => optional($document->cancelled_at)->toDateTimeString(),
            'cancelled_by' => $document->cancelled_by,
            'cancellation_reason' => $document->cancellation_reason,
            'has_issued_snapshot' => is_array($document->issued_snapshot),
            'sri_response' => $document->sri_response,
            'sri_process' => $document->relationLoaded('sriProcess') && $document->sriProcess ? [
                'state' => $document->sriProcess->state->value,
                'stage' => $document->sriProcess->stage,
                'attempts' => $document->sriProcess->attempts,
                'reception_accepted_at' => optional($document->sriProcess->reception_accepted_at)->toDateTimeString(),
                'next_attempt_at' => optional($document->sriProcess->next_attempt_at)->toDateTimeString(),
                'last_error' => $document->sriProcess->last_error,
                'started_at' => optional($document->sriProcess->started_at)->toDateTimeString(),
                'finished_at' => optional($document->sriProcess->finished_at)->toDateTimeString(),
            ] : null,
            'company' => $document->company ? [
                'id' => $document->company->id,
                'name' => $document->company->name,
                'trade_name' => $document->company->trade_name,
                'ruc' => $document->company->ruc,
                'address' => $document->company->address,
                'phone' => $document->company->phone,
                'email' => $document->company->email,
                'environment' => $document->company->environment,
            ] : null,
            'partner' => $document->partner ? [
                'id' => $document->partner->id,
                'name' => $document->partner->name,
                'email' => $document->partner->email,
                'phone' => $document->partner->phone,
                'address' => $document->partner->address,
                'identification_type' => $document->partner->identification_type,
                'identification' => $document->partner->identification,
            ] : null,
            'payment_method' => $document->paymentMethod ? [
                'id' => $document->paymentMethod->id,
                'name' => $document->paymentMethod->name,
                'sri_code' => $document->paymentMethod->sri_code,
            ] : null,
            'payment_term' => $document->paymentTerm ? [
                'id' => $document->paymentTerm->id,
                'name' => $document->paymentTerm->name,
                'days' => (int) $document->paymentTerm->days,
                'active' => (bool) $document->paymentTerm->active,
            ] : null,
            'items' => $document->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'description' => $item->description,
                'quantity' => (float) $item->quantity,
                'source_unit_price' => (float) ($item->source_unit_price ?? $item->unit_price),
                'source_discount' => (float) ($item->source_discount ?? $item->discount),
                'tax_included' => (bool) $item->tax_included,
                'unit_price' => (float) $item->unit_price,
                'discount' => (float) $item->discount,
                'subtotal' => (float) $item->subtotal,
                'tax_rate' => (float) ($item->tax_rate ?? $item->tax?->percentage ?? 0),
                'tax_amount' => (float) ($item->tax_amount ?? 0),
                'total' => (float) ($item->total ?? $item->subtotal),
                'unit_cost_snapshot' => $item->unit_cost_snapshot !== null ? (float) $item->unit_cost_snapshot : null,
                'cost_total_snapshot' => $item->cost_total_snapshot !== null ? (float) $item->cost_total_snapshot : null,
                'cost_snapshot_source' => $item->cost_snapshot_source,
                'cost_snapshot_estimated' => (bool) $item->cost_snapshot_estimated,
                'cost_snapshot_at' => optional($item->cost_snapshot_at)->toDateTimeString(),
                'tax' => $item->tax ? [
                    'id' => $item->tax->id,
                    'name' => $item->tax->name,
                    'percentage' => (float) ($item->tax_rate ?? $item->tax->percentage),
                    'sri_code' => $item->tax->sri_code,
                ] : null,
            ])->values()->all(),
            'receivables' => $document->relationLoaded('receivables')
                ? $document->receivables->map(fn ($receivable) => [
                    'id' => $receivable->id,
                    'installment_number' => (int) $receivable->installment_number,
                    'due_date' => optional($receivable->due_date)->toDateString(),
                    'amount' => (float) $receivable->amount,
                    'paid_amount' => (float) $receivable->paid_amount,
                    'credited_amount' => (float) ($receivable->credited_amount ?? 0),
                    'balance' => (float) $receivable->balance,
                    'status' => $receivable->status,
                ])->values()->all()
                : [],
            'payments' => $document->relationLoaded('payments')
                ? $document->payments->where('entry_type', 'receipt')->map(fn ($payment) => [
                    'id' => $payment->id,
                    'batch_id' => $payment->batch_id,
                    'method' => $payment->method,
                    'payment_method' => $payment->paymentMethod ? [
                        'id' => $payment->paymentMethod->id,
                        'name' => $payment->paymentMethod->name,
                        'type' => $payment->paymentMethod->type,
                        'affects_cash' => (bool) $payment->paymentMethod->affects_cash,
                    ] : null,
                    'amount' => (float) $payment->amount,
                    'received_amount' => $payment->received_amount !== null ? (float) $payment->received_amount : null,
                    'change_amount' => (float) ($payment->change_amount ?? 0),
                    'reference' => $payment->reference,
                    'payment_date' => optional($payment->payment_date)->toDateTimeString(),
                ])->values()->all()
                : [],
            'created_at' => optional($document->created_at)->toDateTimeString(),
            'updated_at' => optional($document->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeInventoryData(Product $product): array
    {
        $inventoryRows = Inventory::query()
            ->with('warehouse:id,name')
            ->where('product_id', $product->id)
            ->get();

        $movements = InventoryMovement::query()
            ->with('warehouse:id,name')
            ->where('product_id', $product->id)
            ->latest('movement_date')
            ->latest()
            ->limit(10)
            ->get();

        $lots = DB::table('inventory_lots')
            ->join('warehouses', 'warehouses.id', '=', 'inventory_lots.warehouse_id')
            ->where('inventory_lots.company_id', $product->company_id)
            ->where('inventory_lots.product_id', $product->id)
            ->orderByRaw('inventory_lots.expires_on ASC NULLS LAST')
            ->orderBy('inventory_lots.batch_code')
            ->get(['inventory_lots.id', 'inventory_lots.warehouse_id', 'warehouses.name as warehouse_name',
                'inventory_lots.batch_code', 'inventory_lots.expires_on', 'inventory_lots.quantity']);
        $lotAllocations = DB::table('inventory_lot_movements')
            ->join('inventory_lots', 'inventory_lots.id', '=', 'inventory_lot_movements.inventory_lot_id')
            ->whereIn('inventory_lot_movements.inventory_movement_id', $movements->pluck('id'))
            ->get(['inventory_lot_movements.inventory_movement_id', 'inventory_lot_movements.quantity',
                'inventory_lots.batch_code', 'inventory_lots.expires_on'])
            ->groupBy('inventory_movement_id');

        $stock = $inventoryRows->reduce(
            fn (BigDecimal $total, Inventory $row): BigDecimal => $total->plus((string) $row->stock),
            BigDecimal::zero()->toScale(6),
        );
        $reservedStock = $inventoryRows->reduce(
            fn (BigDecimal $total, Inventory $row): BigDecimal => $total->plus((string) $row->reserved_stock),
            BigDecimal::zero()->toScale(6),
        );
        $available = $stock->minus($reservedStock);
        if ($available->isNegative()) {
            $available = BigDecimal::zero()->toScale(6);
        }
        $inventoryValue = BigDecimal::of((string) $inventoryRows->sum('inventory_value'))->toScale(2, RoundingMode::HalfUp);
        $minStock = $inventoryRows->pluck('min_stock')->filter(fn ($value) => $value !== null)->min();

        return [
            'summary' => [
                'stock' => (string) $stock,
                'reserved_stock' => (string) $reservedStock,
                'available_stock' => (string) $available,
                'min_stock' => (string) BigDecimal::of((string) ($minStock ?? $product->minimum_stock ?? 0))->toScale(6),
                'average_unit_cost' => $stock->isPositive()
                    ? (string) $inventoryValue->dividedBy($stock, 6, RoundingMode::HalfUp)
                    : '0.000000',
                'inventory_value' => (string) $inventoryValue,
                'cost_is_estimated' => $inventoryRows->contains(fn (Inventory $row): bool => (bool) $row->cost_is_estimated),
                'rows' => $inventoryRows
                    ->map(fn (Inventory $inventory) => self::serializeInventory($inventory))
                    ->values(),
            ],
            'movements' => $movements
                ->map(fn (InventoryMovement $movement) => self::serializeInventoryMovement(
                    $movement,
                    $lotAllocations->get($movement->id, collect())->map(fn ($allocation): array => [
                        'batch_code' => $allocation->batch_code,
                        'expires_on' => $allocation->expires_on,
                        'quantity' => (string) $allocation->quantity,
                    ])->all(),
                ))
                ->values(),
            'lots' => $lots->map(fn ($lot): array => [
                'id' => $lot->id,
                'warehouse_id' => $lot->warehouse_id,
                'warehouse_name' => $lot->warehouse_name,
                'batch_code' => $lot->batch_code,
                'expires_on' => $lot->expires_on,
                'quantity' => (string) $lot->quantity,
            ])->values(),
        ];
    }

    public static function serializeInventory(Inventory $inventory): array
    {
        $stock = BigDecimal::of((string) $inventory->stock)->toScale(6);
        $reserved = BigDecimal::of((string) $inventory->reserved_stock)->toScale(6);
        $available = $stock->minus($reserved);
        if ($available->isNegative()) {
            $available = BigDecimal::zero()->toScale(6);
        }

        return [
            'id' => $inventory->id,
            'product_id' => $inventory->product_id,
            'warehouse_id' => $inventory->warehouse_id,
            'warehouse_name' => $inventory->warehouse?->name ?? null,
            'stock' => (string) $stock,
            'reserved_stock' => (string) $reserved,
            'available_stock' => (string) $available,
            'min_stock' => $inventory->min_stock !== null ? (string) BigDecimal::of((string) $inventory->min_stock)->toScale(6) : null,
            'average_unit_cost' => (string) BigDecimal::of((string) $inventory->average_unit_cost)->toScale(6),
            'inventory_value' => (string) BigDecimal::of((string) $inventory->inventory_value)->toScale(2),
            'cost_is_estimated' => (bool) $inventory->cost_is_estimated,
            'cost_calculated_at' => optional($inventory->cost_calculated_at)->toDateTimeString(),
        ];
    }

    public static function serializeInventoryMovement(InventoryMovement $movement, array $lotAllocations = []): array
    {
        return [
            'id' => $movement->id,
            'product_id' => $movement->product_id,
            'warehouse_id' => $movement->warehouse_id,
            'warehouse_name' => $movement->warehouse?->name ?? null,
            'type' => $movement->type,
            'quantity' => (string) $movement->quantity,
            'quantity_before' => (string) $movement->quantity_before,
            'quantity_after' => (string) $movement->quantity_after,
            'unit_cost' => $movement->unit_cost !== null ? (string) $movement->unit_cost : null,
            'cost_total' => $movement->cost_total !== null ? (string) $movement->cost_total : null,
            'cost_source' => $movement->cost_source,
            'cost_is_estimated' => (bool) $movement->cost_is_estimated,
            'batch' => $movement->batch,
            'lot_allocations' => $lotAllocations,
            'reason' => $movement->reason,
            'reference_id' => $movement->reference_id,
            'reference_type' => $movement->reference_type,
            'movement_date' => optional($movement->movement_date)->toDateTimeString(),
            'created_at' => optional($movement->created_at)->toDateTimeString(),
            'updated_at' => optional($movement->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeProductionOrder(ProductionOrder $productionOrder): array
    {
        return [
            'id' => $productionOrder->id,
            'company_id' => $productionOrder->company_id,
            'product_id' => $productionOrder->product_id,
            'order_number' => $productionOrder->order_number,
            'available_quantity' => (float) $productionOrder->available_quantity,
            'produced_quantity' => (float) $productionOrder->produced_quantity,
            'status' => $productionOrder->status,
            'started_at' => optional($productionOrder->started_at)->toDateTimeString(),
            'completed_at' => optional($productionOrder->completed_at)->toDateTimeString(),
            'notes' => $productionOrder->notes,
            'created_by' => $productionOrder->created_by,
            'created_at' => optional($productionOrder->created_at)->toDateTimeString(),
            'updated_at' => optional($productionOrder->updated_at)->toDateTimeString(),
        ];
    }
}
